<?php

namespace App\Services\OutletShopping;

use App\Models\StockInventory\GoodsReceipt;
use App\Models\StockInventory\GoodsReceiptItem;
use App\Services\StockInventory\InventoryLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** V21-I07: sole route from confirmed staged receiving to exactly-once stock release. */
final class OutletShoppingStagedGrCompletionService
{
    public function __construct(
        private readonly InventoryLedgerService $ledger,
        private readonly OutletShoppingGoodsReceiptService $goodsReceipts,
    ) {
    }

    public function complete(string $grId, string $outletId, array $payload, ?string $actorId): array
    {
        $lines = collect($payload['items'])->map(function (array $row): array {
            $price = trim((string) $row['unit_price_idr']);
            if (! preg_match('/^\d{1,15}$/', $price)) $this->fail('unit_price_idr', 'Harga per satuan wajib Rupiah bulat non-negatif.');
            return [
                'gr_item_id' => (string) $row['gr_item_id'],
                'qty_received_uom' => $this->qty((string) $row['qty_received_uom']),
                'unit_price_idr' => ltrim($price, '0') ?: '0',
                'adjustment_reason' => trim((string) ($row['adjustment_reason'] ?? '')),
                'short_reason' => trim((string) ($row['short_reason'] ?? '')),
            ];
        })->sortBy('gr_item_id')->values()->all();
        if ($lines === [] || count($lines) !== count(array_unique(array_column($lines, 'gr_item_id')))) {
            $this->fail('items', 'Setiap baris GR wajib disertakan tepat satu kali.');
        }
        // Financial adjustment values are part of the idempotency contract.
        $charges = [];
        foreach (['tax_idr', 'shipping_idr', 'discount_idr'] as $field) {
            $raw = trim((string) ($payload[$field] ?? '0'));
            if (! preg_match('/^\d{1,15}$/', $raw)) $this->fail($field, 'Nominal harus Rupiah bulat.');
            $charges[$field] = (int) $raw;
        }
        $hash = hash('sha256', json_encode(['kind' => 'i05-staged-complete',
            'lines' => $lines, 'charges' => $charges], JSON_THROW_ON_ERROR));
        // Preserve old completion retries after I05: the earlier version hashed only line data.
        $legacyHash = hash('sha256', json_encode(['kind' => 'v21-i07-staged-complete',
            'lines' => $lines], JSON_THROW_ON_ERROR));

        DB::transaction(function () use ($grId, $outletId, $payload, $actorId, $hash, $legacyHash, $lines, $charges): void {
            $gr = DB::table('fnb_os_goods_receipts')->where('id', $grId)
                ->where('outlet_id', $outletId)->lockForUpdate()->first();
            abort_unless($gr, 404, 'Goods Receipt tidak ditemukan untuk outlet ini.');
            if ($gr->receiving_mode !== 'staged') $this->fail('workflow', 'Alur GR historis tidak boleh diproses melalui Complete I07.');

            $existing = DB::table('fnb_os_gr_batches')->where('gr_id', $grId)
                ->where('batch_key', $payload['completion_key'])->first();
            if ($existing) {
                $sameNew = hash_equals((string) $existing->payload_hash, $hash);
                $sameLegacy = hash_equals((string) $existing->payload_hash, $legacyHash)
                    && ! array_filter($charges) && ! array_key_exists('tax_idr', $payload)
                    && ! array_key_exists('shipping_idr', $payload)
                    && ! array_key_exists('discount_idr', $payload);
                if ($existing->mode !== 'final' || (! $sameNew && ! $sameLegacy)) {
                    $this->fail('completion_key', 'Key ini telah digunakan untuk isi Complete GR berbeda.');
                }
                return; // Safe retry after timeout: never release canonical stock twice.
            }
            if ($gr->status !== 'draft' || $gr->receiving_confirmed_at === null) {
                $this->fail('status', 'GR belum dikonfirmasi outlet atau sudah Completed.');
            }
            if ((int) $gr->lock_version !== (int) $payload['lock_version']) {
                $this->fail('lock_version', 'GR berubah; buka ulang modal sebelum Complete.');
            }
            $po = DB::table('fnb_os_purchase_orders')->where('id', $gr->po_id)
                ->where('outlet_id', $outletId)->lockForUpdate()->first();
            if (! $po || ! in_array($po->status, ['realizing', 'completed'], true)) {
                $this->fail('po', 'PO belum siap untuk finalisasi GR.');
            }
            $newFlow = $po->status === 'realizing';
            $invoices = DB::table('fnb_os_po_invoices')->where('po_id', $po->id)
                ->where('outlet_id', $outletId)->orderBy('id')->get();
            if ($invoices->isEmpty()) $this->fail('invoice', 'Upload invoice di Receiving Shopping sebelum Complete GR.');
            foreach ($invoices as $invoice) {
                if (! Storage::disk('local')->exists((string) $invoice->storage_path)) {
                    $this->fail('invoice', 'File invoice dari Receiving tidak ditemukan; Complete ditahan.');
                }
            }
            if ($newFlow && DB::table('fnb_os_po_finance_outbox')->where('po_id', $po->id)->exists()) {
                $this->fail('workflow', 'PO memiliki outbox lama namun belum Completed. Perlu rekonsiliasi manual.');
            }

            $grItems = DB::table('fnb_os_goods_receipt_items as gi')
                ->join('fnb_os_purchase_order_items as pi', 'pi.id', '=', 'gi.po_item_id')
                ->where('gi.gr_id', $grId)->orderBy('pi.line_no')
                ->get(['gi.*', 'pi.sku_code_snapshot', 'pi.actual_unit_price_idr', 'pi.conversion_factor_snapshot']);
            $inputs = collect($lines)->keyBy('gr_item_id');
            if ($grItems->isEmpty() || $grItems->count() !== $inputs->count()) {
                $this->fail('items', 'Seluruh baris GR wajib direview.');
            }
            $received = DB::table('fnb_os_receiving_batch_items as bi')
                ->join('fnb_os_receiving_batches as b', 'b.id', '=', 'bi.batch_id')
                ->where('b.gr_id', $grId)->groupBy('bi.gr_item_id')
                ->select('bi.gr_item_id', DB::raw('SUM(bi.qty_delta_uom) as qty'))
                ->pluck('qty', 'gr_item_id');
            $finalStageExists = DB::table('fnb_os_receiving_batches')->where('gr_id', $grId)
                ->where('mode', 'final')->exists();
            if (! $finalStageExists) $this->fail('receiving', 'Batch konfirmasi final dari outlet belum tersedia.');
            $proofs = DB::table('fnb_os_gr_evidences')->where('gr_id', $grId)
                ->where('outlet_id', $outletId)->get()->groupBy('gr_item_id');

            $deltas = [];
            $stockBySku = [];
            $financeLines = [];
            $reviewTotal = 0;
            foreach ($grItems as $item) {
                $input = $inputs->get((string) $item->id);
                if (! $input) $this->fail('items', 'Ada item dari outlet/GR lain atau item yang hilang.');
                $qty = $this->scaled($input['qty_received_uom']);
                $expected = $this->scaled((string) $item->qty_expected_uom);
                $staged = $this->scaled((string) ($received[$item->id] ?? '0'));
                if ($qty > $expected) $this->fail('items', 'Qty review '.$item->sku_code_snapshot.' melebihi PO.');
                $changedQty = $qty !== $staged;
                $price = (int) $input['unit_price_idr'];
                $originalPrice = (int) $item->actual_unit_price_idr;
                $changedPrice = $item->actual_unit_price_idr !== null && $price !== $originalPrice;
                if (($changedQty || $changedPrice || $price === 0) && $input['adjustment_reason'] === '') {
                    $this->fail('adjustment_reason', 'Alasan koreksi Qty/harga atau harga nol wajib pada '.$item->sku_code_snapshot.'.');
                }
                if ($qty < $expected && $input['short_reason'] === '') {
                    $this->fail('short_reason', 'Alasan Qty belum terpenuhi wajib pada '.$item->sku_code_snapshot.'.');
                }
                $itemProofs = $proofs->get((string) $item->id, collect());
                if ($qty > 0 && $itemProofs->isEmpty()) {
                    $this->fail('proof', 'Bukti penerimaan tidak ada untuk '.$item->sku_code_snapshot.'.');
                }
                if ($qty > 0) {
                    foreach ($itemProofs as $proof) {
                        if (! Storage::disk('local')->exists((string) $proof->storage_path)) {
                            $this->fail('proof', 'Berkas bukti hilang untuk '.$item->sku_code_snapshot.'.');
                        }
                    }
                }
                $qtyText = $input['qty_received_uom'];
                $factor = (string) $item->conversion_factor_snapshot;
                if ((float) $factor <= 0) $this->fail('conversion', 'Konversi SKU '.$item->sku_code_snapshot.' tidak valid.');
                $baseQty = $qty > 0 ? $this->decimalProduct($qtyText, $factor) : '0.0000';
                if ($qty > 0 && (float) $baseQty <= 0) $this->fail('conversion', 'Konversi menghasilkan Qty stok nol.');
                $cost = $qty > 0 ? $this->decimalUnitCost((string) $price, $factor) : '0.0000';
                $sku = (string) $item->sku_id;
                if ($qty > 0) {
                    if (! isset($stockBySku[$sku])) $stockBySku[$sku] = ['qty' => 0.0, 'amount' => 0.0];
                    $stockBySku[$sku]['qty'] += (float) $baseQty;
                    $stockBySku[$sku]['amount'] += (float) $baseQty * (float) $cost;
                }
                if ($qty > 0 && $price > intdiv(PHP_INT_MAX - 5000, $qty)) {
                    $this->fail('unit_price_idr', 'Harga kali Qty melebihi batas integer aman.');
                }
                $lineTotal = intdiv($qty * $price + 5000, 10000);
                if ($reviewTotal > PHP_INT_MAX - $lineTotal) $this->fail('unit_price_idr', 'Nilai GR melebihi batas.');
                $reviewTotal += $lineTotal;
                $financeLines[] = [
                    'po_item_id' => (string) $item->po_item_id,
                    'gr_item_id' => $item->id, 'sku_id' => $sku,
                    'qty_po_uom' => (string) $item->qty_expected_uom,
                    'qty_staged_uom' => number_format($staged / 10000, 4, '.', ''),
                    'qty_review_uom' => $qtyText, 'qty_review_base' => $baseQty,
                    'po_unit_price_idr' => (string) $item->actual_unit_price_idr,
                    'gr_unit_price_idr' => $input['unit_price_idr'],
                    'review_line_total_idr' => $lineTotal,
                    'adjustment_reason' => $input['adjustment_reason'] ?: null,
                    'short_reason' => $input['short_reason'] ?: null,
                ];
                $deltas[] = [
                    'item' => $item, 'qty' => $qtyText, 'base' => $baseQty,
                    'price' => $input['unit_price_idr'], 'adjustment_reason' => $input['adjustment_reason'] ?: null,
                    'short_reason' => $qty < $expected ? $input['short_reason'] : null,
                    'status' => $qty < $expected ? 'short_closed' : 'confirmed',
                    'proof_ids' => $itemProofs->pluck('id')->values()->all(),
                ];
            }

            if ($newFlow) {
                // PO is not economically completed until FnB has verified invoice + price.
                // Amounts are calculated from approved GR qty, NOT the full ordered qty.
                $tax = $charges['tax_idr'];
                $shipping = $charges['shipping_idr'];
                $discount = $charges['discount_idr'];
                if ($reviewTotal > PHP_INT_MAX - $tax - $shipping) $this->fail('tax_idr', 'Total transaksi melebihi batas aman.');
                $gross = $reviewTotal + $tax + $shipping;
                if ($discount > $gross) $this->fail('discount_idr', 'Diskon lebih besar dari subtotal + pajak + ongkir.');
                $grand = $gross - $discount;
                if ($grand <= 0 && $reviewTotal > 0) $this->fail('discount_idr', 'Nilai PO tidak boleh nol pada penerimaan positif.');
                // Discounts reducing invoice below gross SKU value reduce the inventory
                // acquisition cost proportionally; preserve the posted-ledger/PO/AP ceiling.
                if ($grand < $reviewTotal && $reviewTotal > 0) {
                    $factor = $grand / $reviewTotal;
                    foreach ($stockBySku as &$stockRow) {
                        $stockRow['amount'] = round($stockRow['amount'] * $factor, 2);
                    }
                    unset($stockRow);
                }
                $now = now();
                foreach ($financeLines as $line) {
                    DB::table('fnb_os_purchase_order_items')->where('id', $line['po_item_id'])
                        ->where('po_id', $po->id)->update([
                            'actual_unit_price_idr' => $line['gr_unit_price_idr'],
                            'actual_line_total_idr' => $line['review_line_total_idr'],
                            'price_note' => ((int) $line['gr_unit_price_idr'] === 0)
                                ? ($line['adjustment_reason'] ?? 'Barang gratis') : null,
                            'updated_at' => $now,
                        ]);
                }
                $snapshot = [
                    'po_id' => $po->id, 'outlet_id' => $outletId,
                    'supplier_id' => $po->supplier_id, 'supplier_name' => $po->supplier_name_snapshot,
                    'request_id' => $po->request_id, 'currency' => 'IDR',
                    'subtotal_idr' => $reviewTotal, 'tax_idr' => $tax,
                    'shipping_idr' => $shipping, 'discount_idr' => $discount,
                    'total_idr' => $grand,
                    'items' => array_map(static fn ($line) => [
                        'po_item_id' => $line['po_item_id'], 'sku_id' => $line['sku_id'],
                        'qty' => $line['qty_review_uom'],
                        'unit_price_idr' => $line['gr_unit_price_idr'],
                        'line_total_idr' => $line['review_line_total_idr'],
                    ], $financeLines),
                    'invoices' => $invoices->map(static fn ($invoice) => [
                        'id' => $invoice->id, 'sha256' => $invoice->sha256,
                    ])->all(),
                ];
                $snapshotHash = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
                DB::table('fnb_os_purchase_orders')->where('id', $po->id)
                    ->where('outlet_id', $outletId)->update([
                        'status' => 'completed', 'completed_at' => $now,
                        'completed_by_user_id' => $actorId,
                        'completion_key' => $payload['completion_key'],
                        'completion_hash' => $snapshotHash,
                        'amount_subtotal_idr' => $reviewTotal,
                        'tax_idr' => $tax, 'shipping_idr' => $shipping,
                        'discount_idr' => $discount, 'amount_grand_total_idr' => $grand,
                        'lock_version' => (int) $po->lock_version + 1, 'updated_at' => $now,
                    ]);
                DB::table('fnb_os_po_finance_outbox')->insert([
                    'id' => (string) Str::ulid(), 'po_id' => $po->id, 'outlet_id' => $outletId,
                    'event_code' => 'OUTLET_SHOPPING_PO_COMPLETED', 'status' => 'pending',
                    'amount_idr' => $grand,
                    'payload_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'attempts' => 0, 'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('fnb_os_po_execution_events')->insert([
                    'id' => (string) Str::ulid(), 'po_id' => $po->id,
                    'event_code' => 'po_completed_from_gr_review', 'actor_user_id' => $actorId,
                    'metadata' => json_encode(['gr_id' => $grId,
                        'subtotal_idr' => $reviewTotal, 'total_idr' => $grand,
                        'finance_posted' => false], JSON_THROW_ON_ERROR),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $date = DB::table('fnb_os_receiving_batches')->where('gr_id', $grId)->max('receipt_date');
            if (! $date) $this->fail('receiving', 'Tanggal penerimaan staging tidak tersedia.');
            $now = now();
            $batchId = (string) Str::ulid();
            $batchNo = (int) DB::table('fnb_os_gr_batches')->where('gr_id', $grId)->max('batch_no') + 1;
            $stockReceiptId = null;
            if ($stockBySku !== []) {
                ksort($stockBySku, SORT_STRING);
                $totalStockValue = round(array_sum(array_column($stockBySku, 'amount')), 2);
                $stockReceipt = GoodsReceipt::query()->create([
                    'gr_number' => 'OS-GR-'.(string) $batchId,
                    'receipt_type' => 'outlet_shopping', 'outlet_id' => $outletId,
                    'purchase_order_id' => null, 'supplier_source_id' => null,
                    // Finance V20-I10 validates this exact canonical receipt marker.
                    'supplier_document_number' => 'FNB-OS:'.$batchId,
                    'receipt_date' => $date, 'status' => GoodsReceipt::STATUS_RELEASED,
                    'currency' => 'IDR', 'total_amount' => $totalStockValue,
                    'notes' => 'Outlet Shopping '.$po->po_number.' · staged review final',
                    'received_by_user_id' => $actorId, 'received_at' => $now,
                    'released_by_user_id' => $actorId, 'released_at' => $now,
                    'created_by_user_id' => $actorId, 'updated_by_user_id' => $actorId,
                ]);
                $stockReceiptId = (string) $stockReceipt->id;
                foreach ($stockBySku as $skuId => $sums) {
                    $base = round($sums['qty'], 4);
                    if ($base <= 0) continue;
                    $unitCost = round($sums['amount'] / $base, 4);
                    GoodsReceiptItem::query()->create([
                        'goods_receipt_id' => $stockReceiptId, 'sku_id' => $skuId,
                        'ordered_qty' => $base, 'received_qty' => $base,
                        'unit_cost' => $unitCost,
                        'line_total' => round($base * $unitCost, 2),
                        'notes' => 'FNB Outlet Shopping '.$gr->gr_number.' · staged final',
                    ]);
                }
                $this->ledger->releaseGoodsReceipt($stockReceipt->load('items'), $actorId);
            }

            DB::table('fnb_os_gr_batches')->insert([
                'id' => $batchId, 'gr_id' => $grId, 'outlet_id' => $outletId,
                'batch_key' => $payload['completion_key'], 'batch_no' => $batchNo,
                'mode' => 'final', 'payload_hash' => $hash, 'status' => 'posted',
                'receipt_date' => $date, 'stock_receipt_id' => $stockReceiptId,
                'received_by_user_id' => $actorId, 'posted_at' => $now,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($deltas as $delta) {
                $item = $delta['item'];
                DB::table('fnb_os_gr_batch_items')->insert([
                    'id' => (string) Str::ulid(), 'batch_id' => $batchId,
                    'gr_item_id' => $item->id, 'qty_delta_uom' => $delta['qty'],
                    'qty_delta_base' => $delta['base'], 'short_reason' => $delta['short_reason'],
                    'proof_ids' => json_encode($delta['proof_ids'], JSON_THROW_ON_ERROR),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('fnb_os_goods_receipt_items')->where('id', $item->id)
                    ->where('gr_id', $grId)->update([
                        'qty_received_uom' => $delta['qty'], 'qty_received_base' => $delta['base'],
                        'review_qty_uom' => $delta['qty'], 'review_unit_price_idr' => $delta['price'],
                        'review_adjustment_reason' => $delta['adjustment_reason'],
                        'status' => $delta['status'], 'short_close_reason' => $delta['short_reason'],
                        'last_received_at' => $this->scaled($delta['qty']) > 0 ? $now : null,
                        'updated_at' => $now,
                    ]);
            }
            DB::table('fnb_os_goods_receipts')->where('id', $grId)->update([
                'status' => 'completed', 'lock_version' => (int) $gr->lock_version + 1,
                'last_received_at' => $now, 'completed_at' => $now,
                'completed_by_user_id' => $actorId,
                'reviewed_at' => $now, 'reviewed_by_user_id' => $actorId,
                'updated_at' => $now,
            ]);
            $snapshot = [
                'gr_id' => $grId, 'po_id' => $po->id, 'outlet_id' => $outletId,
                'status' => 'completed', 'completed_batch_id' => $batchId,
                'stock_receipt_id' => $stockReceiptId,
                // Contract required by OutletShoppingFinancePostingService::receivedStockAmount().
                'stock_receipts' => $stockReceiptId ? [$stockReceiptId] : [],
                'amount_items_reviewed_idr' => $reviewTotal,
                'po_tax_idr' => (string) ($newFlow ? $charges['tax_idr'] : $po->tax_idr),
                'po_shipping_idr' => (string) ($newFlow ? $charges['shipping_idr'] : $po->shipping_idr),
                'po_discount_idr' => (string) ($newFlow ? $charges['discount_idr'] : $po->discount_idr),
                'lines' => $financeLines,
                'finance_status' => 'pending_not_posted',
            ];
            DB::table('fnb_os_gr_finance_outbox')->insert([
                'id' => (string) Str::ulid(), 'gr_id' => $grId, 'outlet_id' => $outletId,
                'event_code' => 'OUTLET_SHOPPING_GR_COMPLETED', 'status' => 'pending',
                'payload_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'attempts' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('fnb_os_gr_events')->insert([
                'id' => (string) Str::ulid(), 'gr_id' => $grId,
                'event_code' => 'staged_gr_completed', 'actor_user_id' => $actorId,
                'metadata' => json_encode([
                    'batch_id' => $batchId, 'stock_receipt_id' => $stockReceiptId,
                    'staged_batches' => DB::table('fnb_os_receiving_batches')->where('gr_id', $grId)->count(),
                    'review_total_idr' => $reviewTotal, 'finance_status' => 'pending_not_posted',
                ], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }, 3);

        return $this->goodsReceipts->detail($grId, $outletId);
    }

    private function qty(string $text): string
    {
        if (! preg_match('/^\d{1,7}(?:\.\d{1,4})?$/', $text)) {
            $this->fail('qty_received_uom', 'Qty review harus decimal non-negatif maksimal 4 desimal.');
        }
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');
        return ((string) (int) $whole).'.'.str_pad($fraction, 4, '0');
    }

    private function scaled(string $text): int
    {
        [$whole, $fraction] = explode('.', $this->qty($text), 2);
        return (int) $whole * 10000 + (int) $fraction;
    }

    private function decimalProduct(string $qty, string $factor): string
    {
        return (string) DB::selectOne(
            'SELECT CAST(ROUND(CAST(? AS DECIMAL(18,4)) * CAST(? AS DECIMAL(18,8)), 4) AS CHAR) AS value',
            [$qty, $factor])->value;
    }

    private function decimalUnitCost(string $price, string $factor): string
    {
        return (string) DB::selectOne(
            'SELECT CAST(ROUND(CAST(? AS DECIMAL(20,0)) / CAST(? AS DECIMAL(18,8)), 4) AS CHAR) AS value',
            [$price, $factor])->value;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
