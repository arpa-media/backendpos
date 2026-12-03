<?php

namespace App\Services\OutletShopping;

use App\Models\StockInventory\GoodsReceipt;
use App\Models\StockInventory\GoodsReceiptItem;
use App\Services\StockInventory\InventoryLedgerService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** I07: per-outlet GR, partial batches, exactly-once canonical stock movement, private evidence. */
class OutletShoppingGoodsReceiptService
{
    public function __construct(private readonly InventoryLedgerService $ledger)
    {
    }

    public function index(?string $outletId, array $filters): array
    {
        $query = DB::table('fnb_os_goods_receipts as gr')
            ->join('fnb_os_purchase_orders as po', 'po.id', '=', 'gr.po_id')
            ->where(static fn ($q) => $q->where('gr.receiving_mode', 'legacy')
                ->orWhereNotNull('gr.receiving_confirmed_at'));
        if ($outletId !== null) {
            $query->where('gr.outlet_id', $outletId);
        } else {
            $query->whereIn('gr.outlet_id', DB::table('outlets')->select('id')->where('type', 'outlet'));
        }
        if (! empty($filters['status'])) $query->where('gr.status', $filters['status']);
        if (! empty($filters['date_from'])) $query->where('gr.created_at', '>=', $filters['date_from'].' 00:00:00');
        if (! empty($filters['date_to'])) $query->where('gr.created_at', '<', \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $filters['date_to'])->addDay()->format('Y-m-d').' 00:00:00');
        if (! empty($filters['q'])) {
            $needle = addcslashes(trim($filters['q']), '%_\\');
            $query->where(static fn ($q) => $q->where('gr.gr_number', 'like', "%{$needle}%")
                ->orWhere('po.po_number', 'like', "%{$needle}%")
                ->orWhere('po.supplier_name_snapshot', 'like', "%{$needle}%"));
        }
        $page = $query->select([
            'gr.id', 'gr.gr_number', 'gr.po_id', 'gr.outlet_id', 'gr.status', 'gr.lock_version',
            'gr.created_at', 'gr.completed_at', 'po.po_number', 'po.supplier_name_snapshot',
            'po.outlet_name_snapshot', 'po.needed_date',
        ])->orderByDesc('gr.created_at')->orderByDesc('gr.id')
            ->paginate(min(max((int) ($filters['per_page'] ?? 20), 5), 100));
        return ['items' => array_map(static fn ($row) => (array) $row, $page->items()),
            'pagination' => ['total' => $page->total(), 'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'from' => $page->firstItem(), 'to' => $page->lastItem()]];
    }

    public function detail(string $grId, string $outletId): array
    {
        $gr = DB::table('fnb_os_goods_receipts as gr')
            ->join('fnb_os_purchase_orders as po', 'po.id', '=', 'gr.po_id')
            ->where('gr.id', $grId)->where('gr.outlet_id', $outletId)
            ->first(['gr.*', 'po.po_number', 'po.supplier_name_snapshot',
                'po.supplier_phone_snapshot', 'po.outlet_name_snapshot', 'po.request_date',
                'po.needed_date', 'po.amount_grand_total_idr', 'po.status as po_status',
                'po.tax_idr as po_tax_idr', 'po.shipping_idr as po_shipping_idr',
                'po.discount_idr as po_discount_idr']);
        abort_unless($gr, 404, 'Goods Receipt tidak ditemukan pada outlet terpilih.');
        $items = DB::table('fnb_os_goods_receipt_items as gi')
            ->join('fnb_os_purchase_order_items as pi', 'pi.id', '=', 'gi.po_item_id')
            ->where('gi.gr_id', $grId)->orderBy('pi.line_no')
            ->get(['gi.*', 'pi.sku_code_snapshot', 'pi.sku_name_snapshot',
                'pi.uom_code_snapshot', 'pi.line_no', 'pi.actual_unit_price_idr',
                'pi.conversion_factor_snapshot'])
            ->map(static fn ($row) => (array) $row)->all();
        $evidenceByItem = DB::table('fnb_os_gr_evidences')->where('gr_id', $grId)
            ->where('outlet_id', $outletId)->orderBy('uploaded_at')
            ->get(['id', 'gr_item_id', 'original_name', 'mime_type', 'byte_size', 'sha256', 'uploaded_at'])
            ->groupBy('gr_item_id');
        foreach ($items as &$item) {
            $item['evidences'] = ($evidenceByItem->get($item['id']) ?? collect())
                ->map(static fn ($evidence) => (array) $evidence)->values()->all();
        }
        unset($item);
        $receivingBatches = [];
        if (($gr->receiving_mode ?? 'legacy') === 'staged') {
            $staged = DB::table('fnb_os_receiving_batch_items as ri')
                ->join('fnb_os_receiving_batches as rb', 'rb.id', '=', 'ri.batch_id')
                ->where('rb.gr_id', $grId)->groupBy('ri.gr_item_id')
                ->select('ri.gr_item_id', DB::raw('SUM(ri.qty_delta_uom) as qty'))
                ->pluck('qty', 'gr_item_id');
            $finalReasons = DB::table('fnb_os_receiving_batch_items as ri')
                ->join('fnb_os_receiving_batches as rb', 'rb.id', '=', 'ri.batch_id')
                ->where('rb.gr_id', $grId)->where('rb.mode', 'final')
                ->pluck('ri.short_reason', 'ri.gr_item_id');
            foreach ($items as &$item) {
                $item['qty_staged_uom'] = (string) ($staged[$item['id']] ?? '0');
                $item['staged_short_reason'] = $finalReasons[$item['id']] ?? null;
            }
            unset($item);
            $receivingBatches = DB::table('fnb_os_receiving_batches')->where('gr_id', $grId)
                ->orderBy('batch_no')->get(['id', 'batch_no', 'mode', 'receipt_date', 'created_at', 'received_by_user_id'])
                ->map(static fn ($row) => (array) $row)->all();
            $batchItems = DB::table('fnb_os_receiving_batch_items as ri')
                ->join('fnb_os_receiving_batches as rb', 'rb.id', '=', 'ri.batch_id')
                ->join('fnb_os_goods_receipt_items as gi', 'gi.id', '=', 'ri.gr_item_id')
                ->join('fnb_os_purchase_order_items as pi', 'pi.id', '=', 'gi.po_item_id')
                ->where('rb.gr_id', $grId)->orderBy('pi.line_no')
                ->get(['ri.batch_id', 'ri.gr_item_id', 'ri.qty_delta_uom', 'ri.short_reason',
                    'ri.proof_ids', 'pi.sku_code_snapshot', 'pi.sku_name_snapshot'])
                ->map(static fn ($row) => (array) $row)->groupBy('batch_id');
            $proofById = $evidenceByItem->flatMap(static fn ($proofGroup) => $proofGroup)->keyBy('id');
            foreach ($receivingBatches as &$batch) {
                $batch['items'] = ($batchItems->get($batch['id']) ?? collect())
                    ->map(static function (array $line) use ($proofById): array {
                        $ids = json_decode((string) $line['proof_ids'], true);
                        $line['proofs'] = collect(is_array($ids) ? $ids : [])->map(
                            static fn ($id) => $proofById->get((string) $id)
                        )->filter()->map(static fn ($proof) => (array) $proof)->values()->all();
                        unset($line['proof_ids']);
                        return $line;
                    })->values()->all();
            }
            unset($batch);
        }
        $batches = DB::table('fnb_os_gr_batches')->where('gr_id', $grId)
            ->orderBy('batch_no')->get(['id', 'batch_no', 'mode', 'status', 'receipt_date',
                'stock_receipt_id', 'posted_at'])->map(static fn ($row) => (array) $row)->all();
        $events = DB::table('fnb_os_gr_events')->where('gr_id', $grId)
            ->orderBy('created_at')->orderBy('id')->limit(200)
            ->get(['id', 'event_code', 'actor_user_id', 'created_at'])
            ->map(static fn ($row) => (array) $row)->all();
        $finance = DB::table('fnb_os_gr_finance_outbox')->where('gr_id', $grId)
            ->first(['id', 'status', 'event_code', 'finance_journal_id']);
        $invoices = DB::table('fnb_os_po_invoices')->where('po_id', $gr->po_id)
            ->where('outlet_id', $outletId)->orderBy('uploaded_at')
            ->get(['id', 'original_name', 'mime_type', 'byte_size', 'sha256', 'uploaded_at'])
            ->map(static fn ($row) => (array) $row)->all();
        return [...((array) $gr), 'items' => $items, 'invoices' => $invoices, 'batches' => $batches,
            'receiving_batches' => $receivingBatches,
            'events' => $events, 'finance_event' => $finance ? (array) $finance : null,
            'finance_posted' => $finance && $finance->status === 'posted' && $finance->finance_journal_id !== null];
    }

    public function uploadEvidence(string $grId, string $itemId, string $outletId,
        string $key, UploadedFile $file, ?string $actorId): array
    {
        $mime = (string) $file->getMimeType();
        $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg',
            'image/png' => 'png', 'image/webp' => 'webp'];
        if (! isset($ext[$mime])) $this->fail('proof', 'Bukti harus PDF/JPEG/PNG/WEBP.');
        $bytes = (int) $file->getSize();
        if ($bytes < 1 || $bytes > 10 * 1024 * 1024) $this->fail('proof', 'Ukuran bukti harus 1 byte sampai 10 MB.');
        $sha = hash_file('sha256', $file->getRealPath());
        DB::transaction(function () use ($grId, $itemId, $outletId, $key, $file,
            $actorId, $sha, $bytes, $mime, $ext): void {
            $gr = $this->lockGr($grId, $outletId);
            $item = DB::table('fnb_os_goods_receipt_items')
                ->where('id', $itemId)->where('gr_id', $grId)->first();
            abort_unless($item, 404, 'Item tidak termasuk GR ini.');
            $existing = DB::table('fnb_os_gr_evidences')->where('gr_item_id', $itemId)
                ->where('client_upload_key', $key)->first();
            if ($existing) {
                if (! hash_equals((string) $existing->sha256, $sha)) {
                    $this->fail('client_upload_key', 'Key upload sama dengan file bukti berbeda.');
                }
                return;
            }
            if ($gr->status === 'completed') $this->fail('status', 'GR Completed tidak dapat ditambah bukti.');
            if (($gr->receiving_mode ?? 'legacy') === 'staged' && $gr->receiving_confirmed_at !== null) {
                $this->fail('status', 'Penerimaan sudah dikonfirmasi; bukti terkunci untuk review FnB Purchasing.');
            }
            $dir = 'outlet-shopping/gr-evidence/'.$outletId.'/'.$grId.'/'.$itemId;
            $path = Storage::disk('local')->putFileAs($dir, $file, (string) Str::ulid().'.'.$ext[$mime]);
            if (! $path) $this->fail('proof', 'Penyimpanan bukti ke disk privat gagal.');
            try {
                $now = now();
                DB::table('fnb_os_gr_evidences')->insert([
                    'id' => (string) Str::ulid(), 'gr_id' => $grId, 'gr_item_id' => $itemId,
                    'outlet_id' => $outletId, 'client_upload_key' => $key,
                    'storage_disk' => 'local', 'storage_path' => $path,
                    'original_name' => mb_substr(basename((string) $file->getClientOriginalName()), 0, 190),
                    'mime_type' => $mime, 'byte_size' => $bytes, 'sha256' => $sha,
                    'uploaded_by_user_id' => $actorId, 'uploaded_at' => $now,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('fnb_os_goods_receipts')->where('id', $grId)->update([
                    'lock_version' => (int) $gr->lock_version + 1, 'updated_at' => $now,
                ]);
                $this->event($grId, 'line_proof_uploaded', $actorId, ['item_id' => $itemId, 'sha256' => $sha]);
            } catch (\Throwable $e) {
                Storage::disk('local')->delete($path);
                throw $e;
            }
        }, 3);
        return $this->detail($grId, $outletId);
    }

    public function downloadEvidence(string $grId, string $evidenceId, string $outletId): StreamedResponse
    {
        $this->findGr($grId, $outletId);
        $file = DB::table('fnb_os_gr_evidences')->where('id', $evidenceId)
            ->where('gr_id', $grId)->where('outlet_id', $outletId)->first();
        abort_unless($file, 404, 'Bukti tidak ditemukan dalam scope GR.');
        abort_unless(Storage::disk('local')->exists((string) $file->storage_path), 404, 'File bukti hilang.');
        return Storage::disk('local')->download((string) $file->storage_path,
            (string) $file->original_name, [
                'Content-Type' => $file->mime_type, 'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store, private',
            ]);
    }

    /** Commit one immutable delivery batch; all FNB GR rows and stock ledgers share ONE DB transaction. */
    public function confirmBatch(string $grId, string $outletId, array $payload, ?string $actorId): array
    {
        $normalized = collect($payload['items'])->map(function (array $row): array {
            $reason = trim((string) ($row['short_reason'] ?? ''));
            return [
                'gr_item_id' => (string) $row['gr_item_id'],
                'qty_delta_uom' => $this->normalizedQty((string) $row['qty_delta_uom']),
                'short_reason' => $reason === '' ? null : $reason,
            ];
        })->sortBy('gr_item_id')->values()->all();
        $mode = (string) $payload['mode'];
        $receiptDate = (string) $payload['receipt_date'];
        if ($receiptDate > now('Asia/Makassar')->toDateString()) {
            $this->fail('receipt_date', 'Tanggal penerimaan tidak boleh melebihi hari ini (Asia/Makassar).');
        }
        $hash = hash('sha256', json_encode([
            'mode' => $mode, 'receipt_date' => $receiptDate, 'items' => $normalized,
        ], JSON_THROW_ON_ERROR));
        DB::transaction(function () use ($grId, $outletId, $payload, $actorId,
            $normalized, $mode, $receiptDate, $hash): void {
            $gr = $this->lockGr($grId, $outletId);
            if (($gr->receiving_mode ?? 'legacy') === 'staged') {
                $this->fail('workflow', 'GR alur Receiving Shopping belum boleh diposting melalui endpoint GR lama. Selesaikan review Purchasing.');
            }
            $existing = DB::table('fnb_os_gr_batches')->where('gr_id', $grId)
                ->where('batch_key', $payload['batch_key'])->first();
            if ($existing) {
                if (! hash_equals((string) $existing->payload_hash, $hash)) {
                    $this->fail('batch_key', 'Batch retry key sudah digunakan untuk isi penerimaan berbeda.');
                }
                return; // Exactly-once response after timeout, even when GR is now Completed.
            }
            if ($gr->status === 'completed') $this->fail('status', 'GR sudah Completed, tidak boleh diposting ulang.');
            if ((int) $gr->lock_version !== (int) $payload['lock_version']) {
                $this->fail('lock_version', 'GR telah berubah; muat ulang detail sebelum menerima stok.');
            }
            $po = DB::table('fnb_os_purchase_orders')->where('id', $gr->po_id)
                ->where('outlet_id', $outletId)->first(['id', 'po_number', 'status']);
            if (! $po || $po->status !== 'completed') $this->fail('po', 'PO belum Completed.');

            $items = DB::table('fnb_os_goods_receipt_items as gi')
                ->join('fnb_os_purchase_order_items as pi', 'pi.id', '=', 'gi.po_item_id')
                ->where('gi.gr_id', $grId)->orderBy('pi.line_no')
                ->get(['gi.*', 'pi.sku_code_snapshot', 'pi.actual_unit_price_idr',
                    'pi.conversion_factor_snapshot']);
            if ($items->isEmpty()) $this->fail('items', 'GR tidak memiliki baris untuk diterima.');
            $lookup = collect($normalized)->keyBy('gr_item_id');
            if ($lookup->count() !== count($normalized)) $this->fail('items', 'Item GR tidak boleh duplikat.');
            $byId = $items->keyBy('id');
            foreach ($lookup->keys() as $itemId) {
                if (! $byId->has($itemId)) $this->fail('items', 'Item tidak terkait ke GR/outlet terpilih.');
            }
            if ($mode === 'final' && $lookup->count() !== $items->count()) {
                $this->fail('items', 'Final GR harus merekonsiliasi semua baris, termasuk Qty 0.');
            }
            $proofs = DB::table('fnb_os_gr_evidences')->where('gr_id', $grId)
                ->where('outlet_id', $outletId)->get()->groupBy('gr_item_id');
            $positive = false;
            $deltas = [];
            $stockBySku = [];
            foreach ($items as $item) {
                $line = $lookup->get((string) $item->id) ?: [
                    'gr_item_id' => (string) $item->id,
                    'qty_delta_uom' => '0.0000', 'short_reason' => null,
                ];
                $expectedScaled = $this->scaled($item->qty_expected_uom);
                $alreadyScaled = $this->scaled($item->qty_received_uom);
                $deltaScaled = $this->scaled($line['qty_delta_uom']);
                if ($alreadyScaled + $deltaScaled > $expectedScaled) {
                    $this->fail('items', "Qty {$item->sku_code_snapshot} melampaui sisa order.");
                }
                $remaining = $expectedScaled - $alreadyScaled - $deltaScaled;
                if ($deltaScaled > 0) $positive = true;
                $needsProof = $deltaScaled > 0 || ($mode === 'final' && $remaining > 0);
                $evidenceRows = $proofs->get((string) $item->id, collect());
                if ($needsProof && $evidenceRows->isEmpty()) {
                    $this->fail('proof', "Upload bukti nota/foto pada {$item->sku_code_snapshot} sebelum konfirmasi.");
                }
                if ($needsProof) {
                    foreach ($evidenceRows as $evidence) {
                        if (! Storage::disk('local')->exists((string) $evidence->storage_path)) {
                            $this->fail('proof', 'File bukti baris tidak ditemukan di penyimpanan privat.');
                        }
                    }
                }
                if ($mode === 'final' && $remaining > 0 && ! $line['short_reason']) {
                    $this->fail('short_reason', "Alasan kurang terima diperlukan untuk {$item->sku_code_snapshot}.");
                }
                if ($deltaScaled > 0) {
                    $factor = (string) $item->conversion_factor_snapshot;
                    if ((float) $factor <= 0) $this->fail('items', 'Konversi UoM pada PO tidak valid.');
                    $baseQty = $this->decimalProduct($line['qty_delta_uom'], $factor);
                    if ((float) $baseQty <= 0) {
                        $this->fail('items', 'Qty base menjadi nol sesudah konversi. Periksa UoM SKU.');
                    }
                    $price = (string) $item->actual_unit_price_idr;
                    if (! preg_match('/^\d{1,15}$/', $price)) $this->fail('items', 'Harga aktual PO tidak tersedia.');
                    $baseUnitCost = $this->decimalUnitCost($price, $factor);
                    $skuId = (string) $item->sku_id;
                    if (! isset($stockBySku[$skuId])) {
                        $stockBySku[$skuId] = ['qty' => 0.0, 'amount' => 0.0];
                    }
                    $stockBySku[$skuId]['qty'] += (float) $baseQty;
                    $stockBySku[$skuId]['amount'] += (float) $baseQty * (float) $baseUnitCost;
                } else {
                    $baseQty = '0.0000';
                }
                $deltas[] = [
                    'item' => $item, 'qty_delta_uom' => $line['qty_delta_uom'],
                    'qty_delta_base' => $baseQty, 'new_qty_scaled' => $alreadyScaled + $deltaScaled,
                    'short_reason' => $mode === 'final' && $remaining > 0 ? $line['short_reason'] : null,
                    'status' => $mode === 'final' && $remaining > 0 ? 'short_closed'
                        : ($remaining === 0 ? 'confirmed' : ($alreadyScaled + $deltaScaled > 0 ? 'partial' : 'pending')),
                    'proof_ids' => $evidenceRows->pluck('id')->values()->all(),
                ];
            }
            if (! $positive && $mode !== 'final') $this->fail('items', 'Batch parsial harus menerima Qty positif.');

            $now = now();
            $batchId = (string) Str::ulid();
            $batchNo = (int) DB::table('fnb_os_gr_batches')->where('gr_id', $grId)->max('batch_no') + 1;
            $stockReceiptId = null;
            if ($positive) {
                // Deterministic per-SKU lock ordering minimizes cross-batch deadlocks.
                ksort($stockBySku, SORT_STRING);
                $totalAmount = round(array_sum(array_column($stockBySku, 'amount')), 2);
                $stockReceipt = GoodsReceipt::query()->create([
                    'gr_number' => 'OS-GR-'.(string) $batchId,
                    'receipt_type' => 'outlet_shopping', 'outlet_id' => $outletId,
                    'purchase_order_id' => null, 'supplier_source_id' => null,
                    'supplier_document_number' => 'FNB-OS:'.$batchId,
                    'receipt_date' => $receiptDate, 'status' => GoodsReceipt::STATUS_RELEASED,
                    'currency' => 'IDR', 'total_amount' => $totalAmount,
                    'notes' => 'Outlet Shopping '.$po->po_number.' · batch '.$batchNo,
                    'received_by_user_id' => $actorId, 'received_at' => $now,
                    'released_by_user_id' => $actorId, 'released_at' => $now,
                    'created_by_user_id' => $actorId, 'updated_by_user_id' => $actorId,
                ]);
                $stockReceiptId = (string) $stockReceipt->id;
                foreach ($stockBySku as $skuId => $sums) {
                    $base = round($sums['qty'], 4);
                    if ($base <= 0) continue;
                    $price = round($sums['amount'] / $base, 4);
                    GoodsReceiptItem::query()->create([
                        'goods_receipt_id' => $stockReceiptId, 'sku_id' => $skuId,
                        'ordered_qty' => $base, 'received_qty' => $base,
                        'unit_cost' => $price, 'line_total' => round($base * $price, 2),
                        'notes' => 'FNB Outlet Shopping '.$gr->gr_number.' · batch '.$batchNo,
                    ]);
                }
                // Existing canonical ledger: locks balance per outlet/SKU, unique reference_line_id.
                $this->ledger->releaseGoodsReceipt($stockReceipt->load('items'), $actorId);
            }

            DB::table('fnb_os_gr_batches')->insert([
                'id' => $batchId, 'gr_id' => $grId, 'outlet_id' => $outletId,
                'batch_key' => $payload['batch_key'], 'batch_no' => $batchNo,
                'mode' => $mode, 'payload_hash' => $hash, 'status' => 'posted',
                'receipt_date' => $receiptDate, 'stock_receipt_id' => $stockReceiptId,
                'received_by_user_id' => $actorId, 'posted_at' => $now,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($deltas as $delta) {
                $item = $delta['item'];
                DB::table('fnb_os_gr_batch_items')->insert([
                    'id' => (string) Str::ulid(), 'batch_id' => $batchId,
                    'gr_item_id' => $item->id,
                    'qty_delta_uom' => $delta['qty_delta_uom'],
                    'qty_delta_base' => $delta['qty_delta_base'],
                    'short_reason' => $delta['short_reason'],
                    'proof_ids' => json_encode($delta['proof_ids'], JSON_THROW_ON_ERROR),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('fnb_os_goods_receipt_items')->where('id', $item->id)
                    ->where('gr_id', $grId)->update([
                        'qty_received_uom' => number_format($delta['new_qty_scaled'] / 10000, 4, '.', ''),
                        'qty_received_base' => number_format((float) $item->qty_received_base + (float) $delta['qty_delta_base'], 4, '.', ''),
                        'status' => $delta['status'],
                        'short_close_reason' => $delta['short_reason'],
                        'last_received_at' => $delta['new_qty_scaled'] > $this->scaled($item->qty_received_uom) ? $now : $item->last_received_at,
                        'updated_at' => $now,
                    ]);
            }
            // Status Completed is reserved for the separate gr.complete endpoint/permission.
            // Even a fully received partial batch stays partial until an authorized final close.
            $completed = $mode === 'final';
            DB::table('fnb_os_goods_receipts')->where('id', $grId)->update([
                'status' => $completed ? 'completed' : 'partial',
                'lock_version' => (int) $gr->lock_version + 1,
                'last_received_at' => $now,
                'completed_at' => $completed ? $now : null,
                'completed_by_user_id' => $completed ? $actorId : null,
                'updated_at' => $now,
            ]);
            $this->event($grId, 'receipt_batch_posted', $actorId, [
                'batch_id' => $batchId, 'batch_no' => $batchNo,
                'stock_receipt_id' => $stockReceiptId, 'mode' => $mode,
            ]);
            if ($completed) {
                $financeSnapshot = [
                    'gr_id' => $grId, 'po_id' => $gr->po_id, 'outlet_id' => $outletId,
                    'status' => 'completed', 'completed_batch_id' => $batchId,
                    'lines' => DB::table('fnb_os_goods_receipt_items')->where('gr_id', $grId)
                        ->orderBy('po_item_id')->get(['po_item_id', 'sku_id',
                            'qty_expected_uom', 'qty_received_uom', 'qty_received_base', 'status'])->all(),
                    'stock_receipts' => DB::table('fnb_os_gr_batches')->where('gr_id', $grId)
                        ->orderBy('batch_no')->pluck('stock_receipt_id')->filter()->values()->all(),
                ];
                DB::table('fnb_os_gr_finance_outbox')->insert([
                    'id' => (string) Str::ulid(), 'gr_id' => $grId, 'outlet_id' => $outletId,
                    'event_code' => 'OUTLET_SHOPPING_GR_COMPLETED', 'status' => 'pending',
                    'payload_snapshot' => json_encode($financeSnapshot, JSON_THROW_ON_ERROR),
                    'attempts' => 0, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->event($grId, 'gr_completed_finance_pending', $actorId,
                    ['batch_id' => $batchId, 'finance_status' => 'PENDING_NOT_POSTED']);
            }
        }, 3);
        return $this->detail($grId, $outletId);
    }

    private function normalizedQty(string $value): string
    {
        $raw = trim($value);
        if (! preg_match('/^\d{1,7}(?:\.\d{1,4})?$/', $raw)) {
            $this->fail('qty_delta_uom', 'Qty harus decimal non-negatif maksimal 4 desimal.');
        }
        [$whole, $decimals] = array_pad(explode('.', $raw, 2), 2, '');
        return ((string) (int) $whole).'.'.str_pad($decimals, 4, '0');
    }

    private function scaled(mixed $value): int
    {
        $raw = $this->normalizedQty((string) $value);
        [$whole, $decimals] = explode('.', $raw, 2);
        return (int) $whole * 10000 + (int) $decimals;
    }

    private function decimalProduct(string $qty, string $factor): string
    {
        $result = DB::selectOne('SELECT CAST(ROUND(CAST(? AS DECIMAL(18,4)) * CAST(? AS DECIMAL(18,8)), 4) AS CHAR) AS value', [$qty, $factor]);
        return (string) $result->value;
    }

    private function decimalUnitCost(string $price, string $factor): string
    {
        $result = DB::selectOne('SELECT CAST(ROUND(CAST(? AS DECIMAL(20,0)) / CAST(? AS DECIMAL(18,8)), 4) AS CHAR) AS value', [$price, $factor]);
        return (string) $result->value;
    }

    private function findGr(string $id, string $outletId): object
    {
        $gr = DB::table('fnb_os_goods_receipts')->where('id', $id)
            ->where('outlet_id', $outletId)->first();
        abort_unless($gr, 404, 'GR tidak ada pada outlet ini.');
        return $gr;
    }

    private function lockGr(string $id, string $outletId): object
    {
        $gr = DB::table('fnb_os_goods_receipts')->where('id', $id)
            ->where('outlet_id', $outletId)->lockForUpdate()->first();
        abort_unless($gr, 404, 'GR tidak ada pada outlet ini.');
        return $gr;
    }

    private function event(string $grId, string $code, ?string $actorId, array $metadata = []): void
    {
        DB::table('fnb_os_gr_events')->insert([
            'id' => (string) Str::ulid(), 'gr_id' => $grId, 'event_code' => $code,
            'actor_user_id' => $actorId, 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
