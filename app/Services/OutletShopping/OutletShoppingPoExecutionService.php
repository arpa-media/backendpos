<?php

namespace App\Services\OutletShopping;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** I06: no Finance posting or stock posting; completion emits immutable pending Finance event + one draft GR. */
class OutletShoppingPoExecutionService
{
    public function __construct(private readonly OutletShoppingDocumentService $documents)
    {
    }

    public function approve(string $id, string $outletId, array $payload, ?User $actor): array
    {
        DB::transaction(function () use ($id, $outletId, $payload, $actor): void {
            $po = $this->lockPo($id, $outletId);
            if ($po->status === 'approved' && (string) $po->approval_key === (string) $payload['approval_key']) return;
            if ($po->status !== 'draft') $this->fail('status', 'PO telah diputuskan; buka ulang detail.');
            $this->checkVersion($po, $payload['lock_version']);
            if (! DB::table('fnb_os_purchase_order_items')->where('po_id', $id)->exists()) {
                $this->fail('items', 'Tidak ada item PO yang dapat diapprove.');
            }
            $now = now();
            DB::table('fnb_os_purchase_orders')->where('id', $id)->update([
                'status' => 'approved', 'lock_version' => (int) $po->lock_version + 1,
                'approval_key' => $payload['approval_key'],
                'approved_by_user_id' => $actor?->id,
                'approved_at' => $now, 'updated_at' => $now,
            ]);
            $this->event($po, 'po_approved', $actor, ['key' => $payload['approval_key']]);
        }, 3);
        return $this->detail($id, $outletId);
    }

    /** I05: open a staged receiving draft BEFORE prices/invoice, without any Finance or stock posting. */
    public function prepareReceiving(string $id, string $outletId, int $version, ?User $actor): array
    {
        DB::transaction(function () use ($id, $outletId, $version, $actor): void {
            $po = $this->lockPo($id, $outletId);
            $existing = DB::table('fnb_os_goods_receipts')->where('po_id', $id)
                ->where('outlet_id', $outletId)->first(['id', 'receiving_mode']);
            if ($existing) {
                if ($existing->receiving_mode !== 'staged') {
                    $this->fail('workflow', 'PO ini memakai alur GR lama.');
                }
                return; // Retry-safe: do not duplicate the GR or change PO version.
            }
            if (! in_array($po->status, ['approved', 'realizing'], true)) {
                $this->fail('status', 'Penerimaan baru hanya dapat dimulai dari PO Approved/Realizing.');
            }
            $this->checkVersion($po, $version);
            $items = DB::table('fnb_os_purchase_order_items')->where('po_id', $id)->orderBy('line_no')->get();
            if ($items->isEmpty()) $this->fail('items', 'PO belum mempunyai item.');
            $now = now();
            $grId = (string) Str::ulid();
            DB::table('fnb_os_goods_receipts')->insert([
                'id' => $grId, 'po_id' => $id, 'request_id' => $po->request_id,
                'outlet_id' => $outletId, 'gr_number' => $po->po_number.'-GR',
                'status' => 'draft', 'receiving_mode' => 'staged', 'lock_version' => 1,
                'created_by_user_id' => $actor?->id, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('fnb_os_goods_receipt_items')->insert($items->map(static fn ($item) => [
                'id' => (string) Str::ulid(), 'gr_id' => $grId,
                'po_item_id' => $item->id, 'sku_id' => $item->sku_id, 'uom_id' => $item->uom_id,
                'qty_expected_uom' => $item->approved_qty_uom,
                'qty_received_uom' => 0, 'qty_received_base' => 0,
                'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
            ])->all());
            DB::table('fnb_os_purchase_orders')->where('id', $id)->where('outlet_id', $outletId)->update([
                'status' => 'realizing', 'realizing_at' => $po->realizing_at ?? $now,
                'lock_version' => (int) $po->lock_version + 1, 'updated_at' => $now,
            ]);
            $this->event($po, 'receiving_opened_before_pricing', $actor, [
                'gr_id' => $grId, 'stock_posted' => false, 'finance_posted' => false,
            ]);
        }, 3);
        return $this->detail($id, $outletId);
    }

    public function startRealization(string $id, string $outletId, int $version, ?User $actor): array
    {
        DB::transaction(function () use ($id, $outletId, $version, $actor): void {
            $po = $this->lockPo($id, $outletId);
            if ($po->status === 'realizing') return;
            if ($po->status !== 'approved') $this->fail('status', 'Realisasi hanya dapat dimulai dari PO Approved.');
            $this->checkVersion($po, $version);
            DB::table('fnb_os_purchase_orders')->where('id', $id)->update([
                'status' => 'realizing', 'realizing_at' => now(),
                'lock_version' => (int) $po->lock_version + 1, 'updated_at' => now(),
            ]);
            $this->event($po, 'realization_started', $actor);
        }, 3);
        return $this->detail($id, $outletId);
    }

    public function savePrices(string $id, string $outletId, array $payload, ?User $actor): array
    {
        DB::transaction(function () use ($id, $outletId, $payload, $actor): void {
            $po = $this->lockPo($id, $outletId);
            if ($po->status !== 'realizing') $this->fail('status', 'Harga hanya dapat diubah selama PO Realizing.');
            if (DB::table('fnb_os_goods_receipts')->where('po_id', $id)->where('outlet_id', $outletId)->exists()) {
                $this->fail('workflow', 'Harga untuk alur penerimaan baru hanya direalisasi di FnB Goods Receipt.');
            }
            $items = DB::table('fnb_os_purchase_order_items')->where('po_id', $id)
                ->orderBy('line_no')->get();
            $input = collect($payload['items'])->keyBy('po_item_id');
            if ($items->isEmpty() || $input->count() !== $items->count()
                || $input->count() !== count($payload['items'])) {
                $this->fail('items', 'Input harga harus memuat seluruh baris PO tepat satu kali.');
            }
            if ($items->pluck('id')->sort()->values()->all() !== $input->keys()->sort()->values()->all()) {
                $this->fail('items', 'Item harga tidak sesuai dengan PO yang dipilih.');
            }
            $linePrices = [];
            $subtotal = 0;
            $unchanged = true;
            foreach ($items as $item) {
                $data = $input->get($item->id);
                $price = $this->rupiah($data['unit_price_idr'], 'items.unit_price_idr');
                $note = $this->note($data['price_note'] ?? null);
                if ($price === 0 && $note === null) {
                    $this->fail('items', "Harga nol untuk {$item->sku_name_snapshot} memerlukan alasan (gratis/bonus).");
                }
                $qty = $this->qtyScaled((string) $item->approved_qty_uom);
                if ($qty > 0 && $price > intdiv(PHP_INT_MAX - 5000, $qty)) {
                    $this->fail('items', 'Nominal x Qty terlalu besar untuk perhitungan Rupiah aman.');
                }
                $total = intdiv($qty * $price + 5000, 10000); // integer rupiah, half-up.
                if ($subtotal > PHP_INT_MAX - $total) $this->fail('items', 'Total PO melampaui batas integer aman.');
                $subtotal += $total;
                $linePrices[] = ['id' => $item->id, 'price' => $price, 'total' => $total, 'note' => $note];
                if ($item->actual_unit_price_idr === null
                    || (int) $item->actual_unit_price_idr !== $price
                    || (int) $item->actual_line_total_idr !== $total
                    || $this->note($item->price_note) !== $note) $unchanged = false;
            }
            $tax = $this->rupiah($payload['tax_idr'] ?? 0, 'tax_idr');
            $shipping = $this->rupiah($payload['shipping_idr'] ?? 0, 'shipping_idr');
            $discount = $this->rupiah($payload['discount_idr'] ?? 0, 'discount_idr');
            if ($subtotal > PHP_INT_MAX - $tax - $shipping) $this->fail('tax_idr', 'Total melebihi batas integer aman.');
            $gross = $subtotal + $tax + $shipping;
            if ($discount > $gross) $this->fail('discount_idr', 'Diskon tidak boleh melebihi subtotal + pajak + ongkir.');
            $grand = $gross - $discount;

            if ($unchanged && $po->amount_subtotal_idr !== null
                && (int) $po->amount_subtotal_idr === $subtotal
                && (int) $po->tax_idr === $tax && (int) $po->shipping_idr === $shipping
                && (int) $po->discount_idr === $discount && (int) $po->amount_grand_total_idr === $grand) return;
            $this->checkVersion($po, $payload['lock_version']);
            $now = now();
            foreach ($linePrices as $line) {
                DB::table('fnb_os_purchase_order_items')->where('id', $line['id'])->where('po_id', $id)->update([
                    'actual_unit_price_idr' => $line['price'],
                    'actual_line_total_idr' => $line['total'],
                    'price_note' => $line['note'], 'updated_at' => $now,
                ]);
            }
            DB::table('fnb_os_purchase_orders')->where('id', $id)->update([
                'amount_subtotal_idr' => $subtotal, 'tax_idr' => $tax,
                'shipping_idr' => $shipping, 'discount_idr' => $discount,
                'amount_grand_total_idr' => $grand,
                'lock_version' => (int) $po->lock_version + 1, 'updated_at' => $now,
            ]);
            $this->event($po, 'realization_prices_saved', $actor, [
                'line_count' => count($linePrices), 'subtotal_idr' => $subtotal,
                'tax_idr' => $tax, 'shipping_idr' => $shipping,
                'discount_idr' => $discount, 'total_idr' => $grand,
            ]);
        }, 3);
        return $this->detail($id, $outletId);
    }

    public function uploadInvoice(string $id, string $outletId, string $key,
        UploadedFile $file, ?User $actor): array
    {
        $mime = (string) $file->getMimeType();
        $extensions = [
            'application/pdf' => 'pdf', 'image/jpeg' => 'jpg',
            'image/png' => 'png', 'image/webp' => 'webp',
        ];
        if (! isset($extensions[$mime])) $this->fail('invoice', 'Invoice harus PDF/JPEG/PNG/WEBP.');
        $sha = hash_file('sha256', $file->getRealPath());
        $bytes = (int) $file->getSize();
        if ($bytes <= 0 || $bytes > 10 * 1024 * 1024) $this->fail('invoice', 'Ukuran invoice wajib 1 byte sampai 10 MB.');

        DB::transaction(function () use ($id, $outletId, $key, $file, $actor, $sha, $bytes, $mime, $extensions): void {
            $po = $this->lockPo($id, $outletId);
            $existing = DB::table('fnb_os_po_invoices')->where('po_id', $id)
                ->where('client_upload_key', $key)->first();
            if ($existing) {
                if (! hash_equals((string) $existing->sha256, $sha)) {
                    $this->fail('client_upload_key', 'Retry key sama tetapi invoice berbeda.');
                }
                return;
            }
            if ($po->status !== 'realizing') $this->fail('status', 'Invoice hanya dapat diunggah saat PO Realizing.');
            $receivingGr = DB::table('fnb_os_goods_receipts')->where('po_id', $id)
                ->where('outlet_id', $outletId)->first(['status', 'receiving_mode', 'receiving_confirmed_at']);
            if ($receivingGr && ($receivingGr->receiving_mode !== 'staged' || $receivingGr->status !== 'draft'
                || $receivingGr->receiving_confirmed_at === null)) {
                $this->fail('invoice', 'Konfirmasi Qty penerimaan dahulu sebelum mengunggah invoice.');
            }
            // PO realizing without GR stays compatible with historical unfinished sessions.
            $name = (string) Str::ulid().'.'.$extensions[$mime];
            $dir = 'outlet-shopping/invoices/'.$outletId.'/'.$id;
            $path = Storage::disk('local')->putFileAs($dir, $file, $name);
            if (! $path) $this->fail('invoice', 'File invoice gagal disimpan ke penyimpanan privat.');
            try {
                $now = now();
                DB::table('fnb_os_po_invoices')->insert([
                    'id' => (string) Str::ulid(), 'po_id' => $id, 'outlet_id' => $outletId,
                    'client_upload_key' => $key, 'storage_disk' => 'local',
                    'storage_path' => $path,
                    'original_name' => mb_substr(basename((string) $file->getClientOriginalName()), 0, 190),
                    'mime_type' => $mime, 'byte_size' => $bytes, 'sha256' => $sha,
                    'uploaded_by_user_id' => $actor?->id, 'uploaded_at' => $now,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('fnb_os_purchase_orders')->where('id', $id)->update([
                    'lock_version' => (int) $po->lock_version + 1, 'updated_at' => $now,
                ]);
                $this->event($po, 'invoice_uploaded', $actor, ['sha256' => $sha, 'size' => $bytes]);
            } catch (\Throwable $e) {
                Storage::disk('local')->delete($path); // orphan prevention on DB rollback.
                throw $e;
            }
        }, 3);
        return $this->detail($id, $outletId);
    }

    public function complete(string $id, string $outletId, array $payload, ?User $actor): array
    {
        DB::transaction(function () use ($id, $outletId, $payload, $actor): void {
            $po = $this->lockPo($id, $outletId);
            if ($po->status === 'completed' && (string) $po->completion_key === (string) $payload['completion_key']) return;
            if ($po->status !== 'realizing') $this->fail('status', 'Complete hanya dapat dilakukan dari PO Realizing.');
            if (DB::table('fnb_os_goods_receipts')->where('po_id', $id)->where('outlet_id', $outletId)->exists()) {
                $this->fail('workflow', 'Alur penerimaan baru wajib Complete di FnB Goods Receipt, bukan di Receiving.');
            }
            $this->checkVersion($po, $payload['lock_version']);
            $items = DB::table('fnb_os_purchase_order_items')->where('po_id', $id)
                ->orderBy('line_no')->get();
            if ($items->isEmpty()) $this->fail('items', 'PO tidak mempunyai baris item.');
            $subtotal = 0;
            foreach ($items as $item) {
                if ($item->actual_unit_price_idr === null || $item->actual_line_total_idr === null) {
                    $this->fail('items', "Harga aktual SKU {$item->sku_code_snapshot} belum diisi.");
                }
                $price = $this->rupiah($item->actual_unit_price_idr, 'actual_unit_price_idr');
                if ($price === 0 && $this->note($item->price_note) === null) {
                    $this->fail('items', 'Harga nol wajib mempunyai alasan.');
                }
                $qty = $this->qtyScaled((string) $item->approved_qty_uom);
                if ($qty > 0 && $price > intdiv(PHP_INT_MAX - 5000, $qty)) $this->fail('items', 'Nominal x Qty overflow.');
                $calculated = intdiv($price * $qty + 5000, 10000);
                if ((int) $item->actual_line_total_idr !== $calculated) $this->fail('items', 'Total item berbeda dari perhitungan server.');
                if ($subtotal > PHP_INT_MAX - $calculated) $this->fail('items', 'Subtotal overflow.');
                $subtotal += $calculated;
            }
            $tax = $this->rupiah($po->tax_idr, 'tax_idr');
            $shipping = $this->rupiah($po->shipping_idr, 'shipping_idr');
            $discount = $this->rupiah($po->discount_idr, 'discount_idr');
            if ($subtotal > PHP_INT_MAX - $tax - $shipping) $this->fail('items', 'Grand total overflow.');
            $gross = $subtotal + $tax + $shipping;
            if ($discount > $gross) $this->fail('discount_idr', 'Diskon melampaui nilai PO.');
            $total = $gross - $discount;
            if ($po->amount_grand_total_idr === null
                || (int) $po->amount_subtotal_idr !== $subtotal
                || (int) $po->amount_grand_total_idr !== $total) {
                $this->fail('items', 'Harga telah berubah; simpan realisasi dan muat ulang.');
            }
            $invoices = DB::table('fnb_os_po_invoices')->where('po_id', $id)->orderBy('id')->get();
            if ($invoices->isEmpty()) $this->fail('invoice', 'Upload minimal satu invoice sebelum Complete.');
            foreach ($invoices as $invoice) {
                if (! Storage::disk('local')->exists((string) $invoice->storage_path)) {
                    $this->fail('invoice', 'File invoice tidak ditemukan; Complete ditahan.');
                }
            }
            $snapshot = [
                'po_id' => $id, 'outlet_id' => $outletId,
                'supplier_id' => $po->supplier_id, 'supplier_name' => $po->supplier_name_snapshot,
                'request_id' => $po->request_id, 'currency' => 'IDR',
                'subtotal_idr' => $subtotal, 'tax_idr' => $tax,
                'shipping_idr' => $shipping, 'discount_idr' => $discount, 'total_idr' => $total,
                'items' => $items->map(static fn ($item) => [
                    'po_item_id' => $item->id, 'sku_id' => $item->sku_id,
                    'uom_id' => $item->uom_id, 'qty' => $item->approved_qty_uom,
                    'unit_price_idr' => $item->actual_unit_price_idr,
                    'line_total_idr' => $item->actual_line_total_idr,
                ])->all(),
                'invoices' => $invoices->map(static fn ($invoice) => [
                    'id' => $invoice->id, 'sha256' => $invoice->sha256,
                ])->all(),
            ];
            $hash = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
            $now = now();
            DB::table('fnb_os_purchase_orders')->where('id', $id)->update([
                'status' => 'completed', 'completed_at' => $now,
                'completed_by_user_id' => $actor?->id,
                'completion_key' => $payload['completion_key'],
                'completion_hash' => $hash, 'lock_version' => (int) $po->lock_version + 1,
                'updated_at' => $now,
            ]);
            $grId = (string) Str::ulid();
            DB::table('fnb_os_goods_receipts')->insert([
                'id' => $grId, 'po_id' => $id, 'request_id' => $po->request_id,
                'outlet_id' => $outletId, 'gr_number' => $po->po_number.'-GR',
                'status' => 'draft', 'receiving_mode' => 'staged', 'lock_version' => 1,
                'created_by_user_id' => $actor?->id,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('fnb_os_goods_receipt_items')->insert($items->map(static fn ($item) => [
                'id' => (string) Str::ulid(), 'gr_id' => $grId,
                'po_item_id' => $item->id, 'sku_id' => $item->sku_id,
                'uom_id' => $item->uom_id, 'qty_expected_uom' => $item->approved_qty_uom,
                'qty_received_uom' => 0, 'qty_received_base' => 0,
                'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
            ])->all());
            DB::table('fnb_os_po_finance_outbox')->insert([
                'id' => (string) Str::ulid(), 'po_id' => $id, 'outlet_id' => $outletId,
                'event_code' => 'OUTLET_SHOPPING_PO_COMPLETED',
                'status' => 'pending', 'amount_idr' => $total,
                'payload_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'attempts' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->event($po, 'po_completed_gr_draft', $actor, [
                'gr_id' => $grId, 'grand_total_idr' => $total,
                'finance_event_status' => 'PENDING_NOT_POSTED',
                'completion_hash' => $hash,
            ]);
        }, 3);
        return $this->detail($id, $outletId);
    }

    public function detail(string $id, string $outletId): array
    {
        $po = $this->documents->show($id, $outletId);
        $invoices = DB::table('fnb_os_po_invoices')->where('po_id', $id)->where('outlet_id', $outletId)
            ->orderByDesc('uploaded_at')->get([
                'id', 'original_name', 'mime_type', 'byte_size', 'sha256', 'uploaded_at',
            ])->map(static fn ($item) => (array) $item)->all();
        $gr = DB::table('fnb_os_goods_receipts')->where('po_id', $id)->where('outlet_id', $outletId)
            ->first(['id', 'gr_number', 'status', 'lock_version', 'receiving_mode']);
        $finance = DB::table('fnb_os_po_finance_outbox')->where('po_id', $id)->where('outlet_id', $outletId)
            ->first(['id', 'status', 'event_code', 'finance_journal_id']);
        $events = DB::table('fnb_os_po_execution_events')->where('po_id', $id)
            ->orderBy('created_at')->orderBy('id')->limit(100)
            ->get(['id', 'event_code', 'actor_user_id', 'created_at'])
            ->map(static fn ($row) => (array) $row)->all();
        // The optional audit table is introduced in the same deployment. Allow
        // existing detail reads before its migration has been applied.
        $supplierHistory = [];
        if (Schema::hasTable('fnb_os_po_supplier_changes')) {
            $historyRows = DB::table('fnb_os_po_supplier_changes')->where('po_id', $id)
                ->where('outlet_id', $outletId)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(50)
                ->get(['id', 'before_snapshot', 'after_snapshot', 'reason', 'actor_user_id', 'created_at']);
            if ($historyRows->isNotEmpty()) {
                $actors = app(OutletShoppingActorNameResolver::class);
                $names = $actors->namesFor($historyRows->pluck('actor_user_id')->all());
                $supplierHistory = $historyRows->map(static function ($row) use ($actors, $names) {
                    $before = json_decode((string) $row->before_snapshot, true) ?: [];
                    $after = json_decode((string) $row->after_snapshot, true) ?: [];
                    return [
                        'id' => $row->id, 'created_at' => $row->created_at,
                        'actor_name' => $actors->label($row->actor_user_id, $names),
                        'from_supplier' => $before['supplier_name'] ?? '-',
                        'to_supplier' => $after['supplier_name'] ?? '-',
                        'from_phone' => $before['supplier_phone'] ?? '-',
                        'to_phone' => $after['supplier_phone'] ?? '-',
                        'reason' => $row->reason,
                        'old_approved_at' => $before['approved_at'] ?? null,
                        'wa_message_version' => $after['wa_version'] ?? null,
                    ];
                })->all();
            }
        }
        return [
            ...$po, 'invoices' => $invoices,
            'goods_receipt' => $gr ? (array) $gr : null,
            'finance_event' => $finance ? (array) $finance : null,
            'execution_events' => $events,
            'supplier_change_history' => $supplierHistory,
            'prices_recorded' => collect($po['items'])->every(static fn ($item) => $item['actual_unit_price_idr'] !== null),
            'finance_posted' => $finance && $finance->status === 'posted' && $finance->finance_journal_id !== null,
            'goods_receipt_created' => $gr !== null,
        ];
    }

    public function downloadInvoice(string $poId, string $invoiceId, string $outletId): StreamedResponse
    {
        $this->findPo($poId, $outletId);
        $invoice = DB::table('fnb_os_po_invoices')->where('id', $invoiceId)
            ->where('po_id', $poId)->where('outlet_id', $outletId)->first();
        abort_unless($invoice, 404, 'Invoice tidak ditemukan di PO/outlet ini.');
        abort_unless(Storage::disk('local')->exists((string) $invoice->storage_path), 404,
            'File invoice tidak ditemukan.');
        return Storage::disk('local')->download((string) $invoice->storage_path,
            (string) $invoice->original_name, [
                'Content-Type' => $invoice->mime_type,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store, private',
            ]);
    }

    private function rupiah(mixed $value, string $field): int
    {
        $raw = trim((string) $value);
        if (! preg_match('/^\d{1,15}$/', $raw)) $this->fail($field, 'Nominal wajib integer Rupiah non-negatif (tanpa titik/koma).');
        if (strlen($raw) > 15 || (float) $raw > PHP_INT_MAX) $this->fail($field, 'Nominal terlalu besar.');
        return (int) $raw;
    }

    private function qtyScaled(string $value): int
    {
        if (! preg_match('/^(\d{1,14})(?:\.(\d{1,4}))?$/', $value, $matches)) {
            $this->fail('qty', 'Format Qty tidak sesuai skala 4 desimal.');
        }
        $integer = (int) $matches[1];
        if ($integer > intdiv(PHP_INT_MAX, 10000)) $this->fail('qty', 'Qty melebihi batas integer aman.');
        return $integer * 10000 + (int) str_pad($matches[2] ?? '', 4, '0');
    }

    private function checkVersion(object $po, mixed $version): void
    {
        if ((int) $po->lock_version !== (int) $version) {
            $this->fail('lock_version', 'PO telah berubah; muat ulang sebelum melakukan aksi.');
        }
    }

    private function note(mixed $value): ?string
    {
        $result = trim((string) ($value ?? ''));
        return $result === '' ? null : $result;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }

    private function lockPo(string $id, string $outletId): object
    {
        $po = DB::table('fnb_os_purchase_orders')->where('id', $id)
            ->where('outlet_id', $outletId)->lockForUpdate()->first();
        abort_unless($po, 404, 'PO tidak ditemukan untuk outlet ini.');
        return $po;
    }

    private function findPo(string $id, string $outletId): object
    {
        $po = DB::table('fnb_os_purchase_orders')->where('id', $id)
            ->where('outlet_id', $outletId)->first();
        abort_unless($po, 404, 'PO tidak ditemukan untuk outlet ini.');
        return $po;
    }

    private function event(object $po, string $code, ?User $actor, array $metadata = []): void
    {
        DB::table('fnb_os_po_execution_events')->insert([
            'id' => (string) Str::ulid(), 'po_id' => $po->id,
            'event_code' => $code, 'actor_user_id' => $actor?->id,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
