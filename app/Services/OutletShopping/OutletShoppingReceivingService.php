<?php

namespace App\Services\OutletShopping;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** V21-I06: immutable receiving snapshots, with NO stock or Finance mutation. */
class OutletShoppingReceivingService
{
    public function __construct(
        private readonly OutletShoppingPoExecutionService $poExecution,
        private readonly OutletShoppingGoodsReceiptService $goodsReceipts,
    ) {
    }

    public function index(string $outletId, array $filters): array
    {
        $query = DB::table('fnb_os_purchase_orders as po')
            ->leftJoin('fnb_os_goods_receipts as gr', function ($join): void {
                $join->on('gr.po_id', '=', 'po.id');
            })
            ->where('po.outlet_id', $outletId)
            ->where(static fn ($q) => $q->whereIn('po.status', ['approved', 'realizing'])
                ->orWhere('gr.receiving_mode', 'staged'));
        if (! empty($filters['status'])) $query->where('po.status', $filters['status']);
        if (! empty($filters['date_from'])) $query->whereDate('po.request_date', '>=', $filters['date_from']);
        if (! empty($filters['date_to'])) $query->whereDate('po.request_date', '<=', $filters['date_to']);
        if (! empty($filters['q'])) {
            $needle = addcslashes(trim((string) $filters['q']), '%_\\');
            $query->where(static fn ($q) => $q->where('po.po_number', 'like', "%{$needle}%")
                ->orWhere('po.supplier_name_snapshot', 'like', "%{$needle}%"));
        }
        $page = $query->select([
            'po.id', 'po.po_number', 'po.request_id', 'po.supplier_name_snapshot',
            'po.outlet_name_snapshot', 'po.request_date', 'po.needed_date', 'po.status',
            'gr.id as gr_id', 'gr.gr_number', 'gr.receiving_mode', 'gr.receiving_confirmed_at',
        ])->orderByDesc('po.created_at')->orderByDesc('po.id')
            ->paginate(min(max((int) ($filters['per_page'] ?? 20), 5), 100));
        return ['items' => array_map(static fn ($row) => (array) $row, $page->items()),
            'pagination' => ['total' => $page->total(), 'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'from' => $page->firstItem(), 'to' => $page->lastItem()]];
    }

    public function detail(string $poId, string $outletId): array
    {
        $po = $this->poExecution->detail($poId, $outletId);
        if (! in_array((string) $po['status'], ['approved', 'realizing', 'completed'], true)) {
            $this->fail('status', 'Receiving Shopping hanya untuk PO yang telah diapprove.');
        }
        $gr = null;
        $batches = [];
        if (! empty($po['goods_receipt']['id'])) {
            $grId = (string) $po['goods_receipt']['id'];
            $mode = DB::table('fnb_os_goods_receipts')->where('id', $grId)
                ->where('outlet_id', $outletId)->value('receiving_mode');
            if ($mode !== 'staged') $this->fail('workflow', 'PO lama menggunakan alur GR historis, bukan Receiving Shopping baru.');
            $gr = $this->goodsReceipts->detail($grId, $outletId);
            $received = DB::table('fnb_os_receiving_batch_items as bi')
                ->join('fnb_os_receiving_batches as b', 'b.id', '=', 'bi.batch_id')
                ->where('b.gr_id', $grId)->groupBy('bi.gr_item_id')
                ->select('bi.gr_item_id', DB::raw('SUM(bi.qty_delta_uom) as received_qty'))
                ->pluck('received_qty', 'gr_item_id');
            foreach ($gr['items'] as &$item) {
                $staged = (string) ($received[$item['id']] ?? '0');
                $item['qty_staged_uom'] = $staged;
                $item['qty_remaining_uom'] = number_format(
                    max(0, (float) $item['qty_expected_uom'] - (float) $staged), 4, '.', '');
            }
            unset($item);
            $batches = DB::table('fnb_os_receiving_batches')
                ->where('gr_id', $grId)->orderBy('batch_no')
                ->get(['id', 'batch_no', 'mode', 'receipt_date', 'created_at', 'received_by_user_id'])
                ->map(static fn ($row) => (array) $row)->all();
        }
        return ['po' => $po, 'gr' => $gr, 'receiving_batches' => $batches,
            'receiving_confirmed' => $gr && $gr['receiving_confirmed_at'] !== null,
            'next_stage' => $gr && $gr['receiving_confirmed_at'] !== null
                ? '/fnb-purchasing/outlet-shopping/goods-receipts' : null];
    }

    public function uploadProofs(string $poId, string $outletId, array $itemIds,
        string $key, UploadedFile $file, ?string $actorId): array
    {
        $gr = $this->stagedGr($poId, $outletId);
        if ($gr->receiving_confirmed_at !== null) {
            $this->fail('status', 'Penerimaan sudah dikonfirmasi, bukti terkunci untuk review Purchasing.');
        }
        $ids = array_values(array_unique(array_map('strval', $itemIds)));
        if ($ids === [] || count($ids) !== count($itemIds) || count($ids) > 100) {
            $this->fail('gr_item_ids', 'Pilih 1–100 item unik untuk upload bukti.');
        }
        $valid = DB::table('fnb_os_goods_receipt_items')->where('gr_id', $gr->id)
            ->whereIn('id', $ids)->pluck('id')->map(static fn ($id) => (string) $id)->all();
        if (count($valid) !== count($ids)) $this->fail('gr_item_ids', 'Bukti memuat item dari GR/outlet lain.');
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            // Per-line idempotency means a partial bulk failure can be retried safely.
            $this->goodsReceipts->uploadEvidence((string) $gr->id, $id, $outletId, $key, $file, $actorId);
        }
        return $this->detail($poId, $outletId);
    }

    public function downloadProof(string $poId, string $outletId, string $evidenceId): StreamedResponse
    {
        $gr = $this->stagedGr($poId, $outletId);
        return $this->goodsReceipts->downloadEvidence((string) $gr->id, $evidenceId, $outletId);
    }

    public function stage(string $poId, string $outletId, array $payload, string $mode, ?string $actorId): array
    {
        $normalized = collect($payload['items'])->map(function (array $item): array {
            $qty = $this->normalizedQty((string) $item['qty_delta_uom']);
            $reason = trim((string) ($item['short_reason'] ?? ''));
            return ['gr_item_id' => (string) $item['gr_item_id'], 'qty_delta_uom' => $qty,
                'short_reason' => $reason === '' ? null : $reason];
        })->sortBy('gr_item_id')->values()->all();
        $date = (string) $payload['receipt_date'];
        if ($date > now('Asia/Makassar')->toDateString()) {
            $this->fail('receipt_date', 'Tanggal terima tidak boleh lebih besar dari business date WITA.');
        }
        $hash = hash('sha256', json_encode(['mode' => $mode, 'date' => $date,
            'items' => $normalized], JSON_THROW_ON_ERROR));

        DB::transaction(function () use ($poId, $outletId, $payload, $mode, $actorId, $date, $hash, $normalized): void {
            $gr = DB::table('fnb_os_goods_receipts')->where('po_id', $poId)
                ->where('outlet_id', $outletId)->lockForUpdate()->first();
            abort_unless($gr, 404, 'Buka form penerimaan dari PO Approved terlebih dahulu.');
            if ($gr->receiving_mode !== 'staged') $this->fail('workflow', 'GR historis tidak bisa diproses Receiving Shopping.');
            $existing = DB::table('fnb_os_receiving_batches')->where('gr_id', $gr->id)
                ->where('batch_key', $payload['batch_key'])->first();
            if ($existing) {
                if (! hash_equals((string) $existing->payload_hash, $hash)) {
                    $this->fail('batch_key', 'Key retry digunakan untuk batch penerimaan berbeda.');
                }
                return;
            }
            if ($gr->status !== 'draft' || $gr->receiving_confirmed_at !== null) {
                $this->fail('status', 'Penerimaan telah dikonfirmasi atau GR sudah final.');
            }
            if ((int) $gr->lock_version !== (int) $payload['lock_version']) {
                $this->fail('lock_version', 'Bukti/Qty berubah; muat ulang sebelum konfirmasi.');
            }
            $po = DB::table('fnb_os_purchase_orders')->where('id', $poId)
                ->where('outlet_id', $outletId)->first(['status']);
            if (! $po || ! in_array($po->status, ['realizing', 'completed'], true)) {
                $this->fail('po', 'PO belum siap untuk penerimaan.');
            }
            $grItems = DB::table('fnb_os_goods_receipt_items')->where('gr_id', $gr->id)->orderBy('id')->get();
            $input = collect($normalized)->keyBy('gr_item_id');
            if ($grItems->isEmpty() || $input->count() !== $grItems->count()
                || count($normalized) !== $grItems->count()) {
                $this->fail('items', 'Kirim semua item GR satu kali, termasuk baris Qty nol.');
            }
            $received = DB::table('fnb_os_receiving_batch_items as bi')
                ->join('fnb_os_receiving_batches as b', 'b.id', '=', 'bi.batch_id')
                ->where('b.gr_id', $gr->id)->groupBy('bi.gr_item_id')
                ->select('bi.gr_item_id', DB::raw('SUM(bi.qty_delta_uom) as received_qty'))
                ->pluck('received_qty', 'gr_item_id');
            $proofs = DB::table('fnb_os_gr_evidences')->where('gr_id', $gr->id)
                ->where('outlet_id', $outletId)->get()->groupBy('gr_item_id');
            $rows = [];
            $positive = false;
            foreach ($grItems as $item) {
                $choice = $input->get((string) $item->id);
                if (! $choice) $this->fail('items', 'Ada item GR yang tidak tersedia dalam payload.');
                $delta = $this->scaled($choice['qty_delta_uom']);
                $already = $this->scaled((string) ($received[$item->id] ?? '0'));
                $expected = $this->scaled((string) $item->qty_expected_uom);
                if ($already + $delta > $expected) $this->fail('items', 'Qty terima melewati Qty PO untuk item '.$item->id);
                $remaining = $expected - $already - $delta;
                if ($delta > 0) $positive = true;
                // Bukti diwajibkan untuk barang fisik yang diterima. Selisih nol
                // pada final cukup alasan tertulis, termasuk barang tidak dikirim.
                $needsProof = $delta > 0;
                $itemProofs = $proofs->get($item->id, collect());
                if ($needsProof && $itemProofs->isEmpty()) {
                    $this->fail('proof', 'Bukti per item wajib untuk penerimaan/selisih: '.$item->id);
                }
                if ($needsProof) {
                    foreach ($itemProofs as $proof) {
                        if (! Storage::disk('local')->exists((string) $proof->storage_path)) {
                            $this->fail('proof', 'File bukti item hilang dari penyimpanan privat: '.$item->id);
                        }
                    }
                }
                if ($mode === 'final' && $remaining > 0 && ! $choice['short_reason']) {
                    $this->fail('short_reason', 'Alasan Qty tidak terpenuhi wajib diisi untuk item '.$item->id);
                }
                $rows[] = ['id' => (string) Str::ulid(), 'gr_item_id' => $item->id,
                    'qty_delta_uom' => $choice['qty_delta_uom'],
                    'short_reason' => $mode === 'final' && $remaining > 0 ? $choice['short_reason'] : null,
                    'proof_ids' => json_encode($itemProofs->pluck('id')->all(), JSON_THROW_ON_ERROR)];
            }
            if (! $positive && $mode !== 'final') $this->fail('items', 'Batch parsial wajib menerima minimal satu Qty positif.');
            $now = now();
            $batchId = (string) Str::ulid();
            $batchNo = (int) DB::table('fnb_os_receiving_batches')->where('gr_id', $gr->id)->max('batch_no') + 1;
            DB::table('fnb_os_receiving_batches')->insert([
                'id' => $batchId, 'gr_id' => $gr->id, 'outlet_id' => $outletId,
                'batch_key' => $payload['batch_key'], 'batch_no' => $batchNo,
                'mode' => $mode, 'payload_hash' => $hash, 'receipt_date' => $date,
                'received_by_user_id' => $actorId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('fnb_os_receiving_batch_items')->insert(array_map(static fn (array $row) => [
                ...$row, 'batch_id' => $batchId, 'created_at' => $now, 'updated_at' => $now,
            ], $rows));
            DB::table('fnb_os_goods_receipts')->where('id', $gr->id)->update([
                'lock_version' => (int) $gr->lock_version + 1,
                'receiving_confirmed_at' => $mode === 'final' ? $now : null,
                'updated_at' => $now,
            ]);
            DB::table('fnb_os_gr_events')->insert([
                'id' => (string) Str::ulid(), 'gr_id' => $gr->id,
                'event_code' => $mode === 'final' ? 'receiving_confirmed_for_fnb' : 'receiving_partial_staged',
                'actor_user_id' => $actorId,
                'metadata' => json_encode(['batch_id' => $batchId, 'batch_no' => $batchNo,
                    'stock_posted' => false, 'finance_posted' => false], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }, 3);
        return $this->detail($poId, $outletId);
    }

    private function stagedGr(string $poId, string $outletId): object
    {
        $gr = DB::table('fnb_os_goods_receipts')->where('po_id', $poId)
            ->where('outlet_id', $outletId)->first();
        abort_unless($gr && $gr->receiving_mode === 'staged', 404, 'Draft GR Receiving Shopping belum tersedia.');
        return $gr;
    }

    private function normalizedQty(string $value): string
    {
        $value = trim($value);
        if (! preg_match('/^\d{1,7}(?:\.\d{1,4})?$/', $value)) {
            $this->fail('qty_delta_uom', 'Qty wajib non-negatif, maksimal empat angka desimal.');
        }
        [$int, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        return ((string) (int) $int).'.'.str_pad($fraction, 4, '0');
    }

    private function scaled(string $value): int
    {
        [$int, $fraction] = explode('.', $this->normalizedQty($value), 2);
        return ((int) $int * 10000) + (int) $fraction;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
