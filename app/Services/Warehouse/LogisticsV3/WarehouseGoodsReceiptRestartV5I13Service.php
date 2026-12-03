<?php
namespace App\Services\Warehouse\LogisticsV3;

use App\Models\StockInventory\InventoryBalance;
use App\Models\StockInventory\InventoryMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A GR is credited to outlet stock at SUBMITTED, not at Completed.
 * V5-I13 supports safe restart only when the original credit can be reversed,
 * preserving append-only stock movements and original event snapshots.
 */
final class WarehouseGoodsReceiptRestartV5I13Service
{
    public function __construct(private readonly WarehouseLogisticsV3Service $logistics) {}

    public function restart(string $warehouseId, string $id, string $actorId, string $reason): array
    {
        if (! Schema::hasColumn('wh_v3_goods_receipts', 'v5_i13_receive_cycle')
            || ! Schema::hasColumn('wh_v3_goods_receipt_items', 'v5_i13_movement_line_id')) {
            throw ValidationException::withMessages(['migration'=>['Jalankan migration V5-I13 sebelum menggunakan Ulang GR.']]);
        }
        DB::transaction(function () use ($warehouseId, $id, $actorId, $reason): void {
            // Lock DO first: the outlet receiving endpoint locks DO before GR.
            $candidate = DB::table('wh_v3_goods_receipts')->where('warehouse_id', $warehouseId)->where('id', $id)->first(['delivery_order_id']);
            if (! $candidate) abort(404);
            $do = DB::table('wh_v3_delivery_orders')->where('id', $candidate->delivery_order_id)
                ->where('warehouse_id', $warehouseId)->lockForUpdate()->first();
            if (! $do) abort(404);
            $gr = DB::table('wh_v3_goods_receipts')->where('warehouse_id', $warehouseId)
                ->where('id', $id)->where('delivery_order_id', $do->id)->lockForUpdate()->first();
            if (! $gr) abort(404);
            if ((string) $gr->status !== 'submitted' || (string) $do->status !== 'receiving') {
                throw ValidationException::withMessages(['status'=>['Ulang GR hanya untuk receiving outlet submitted yang belum Complete.']]);
            }
            if ((string) $do->destination_type !== 'outlet' || (string) $do->source_type === 'transfer_stock') {
                throw ValidationException::withMessages(['status'=>['Transfer Stock/customer menggunakan workflow penerimaan berbeda; Ulang GR ini hanya untuk outlet.']]);
            }
            if ($gr->outgoing_invoice_id || $gr->completed_at || DB::table('wh_v3_outgoing_invoices')->where('goods_receipt_id', $id)->exists()) {
                throw ValidationException::withMessages(['invoice'=>['GR sudah memiliki invoice/posting lanjutan. Gunakan proses koreksi Finance resmi.']]);
            }
            if (Schema::hasTable('wh_v3_partial_receipt_batches') && DB::table('wh_v3_partial_receipt_batches')->where('goods_receipt_id', $id)->exists()) {
                throw ValidationException::withMessages(['status'=>['GR ini menggunakan Partial Receive; gunakan koreksi batch khusus, tidak dapat Ulang GR sederhana.']]);
            }
            if (Schema::hasColumn('wh_v3_goods_receipts', 'destination_ledger_posting_id') && $gr->destination_ledger_posting_id) {
                throw ValidationException::withMessages(['stock'=>['Penerimaan memiliki ledger transfer tujuan dan tidak dapat diulang dari menu ini.']]);
            }
            $items = DB::table('wh_v3_goods_receipt_items')->where('goods_receipt_id', $id)
                ->orderBy('sku_id')->orderBy('id')->lockForUpdate()->get();
            if ($items->isEmpty()) throw ValidationException::withMessages(['items'=>['GR tidak memiliki item.']]);
            $posted = [];
            foreach ($items as $item) {
                $lineId = (string) ($item->v5_i13_movement_line_id ?: $item->id);
                $movement = InventoryMovement::query()->where('movement_type', 'goods_receipt')
                    ->where('reference_type', 'wh_v3_goods_receipt')->where('reference_id', $id)
                    ->where('reference_line_id', $lineId)->first();
                $qty = round((float) $item->received_qty_base, 4);
                if ($qty > 0.0001 && (! $movement || abs((float) $movement->quantity - $qty) > 0.0001)) {
                    throw ValidationException::withMessages(['stock'=>['Stock posting GR tidak sesuai qty: proses dihentikan untuk rekonsiliasi manual.']]);
                }
                if ($qty <= 0.0001 && $movement) {
                    throw ValidationException::withMessages(['stock'=>['Ditemukan stock posting pada item qty nol; koreksi otomatis dibatalkan.']]);
                }
                if ($movement) $posted[] = ['item'=>$item, 'movement'=>$movement];
            }
            // Never alter a later SKU movement or a consumed balance: this is a strict audit-safe reversal.
            $bySku = collect($posted)->groupBy(fn ($entry) => (string) $entry['item']->sku_id);
            $balances = [];
            foreach ($bySku as $skuId => $skuEntries) {
                // V5-I13-RACE: lock balance before scanning later movements to serialize competing stock postings.
                $balance = InventoryBalance::query()->where('outlet_id', $gr->destination_id)->where('sku_id', $skuId)->lockForUpdate()->first();
                if (! $balance) throw ValidationException::withMessages(['stock'=>['Saldo stok outlet tidak ditemukan untuk SKU '.$skuId]]);
                $start = $skuEntries->min(fn ($e) => $e['movement']->created_at?->format('Y-m-d H:i:s'));
                if (InventoryMovement::query()->where('outlet_id', $gr->destination_id)->where('sku_id', $skuId)
                    ->where('reference_id', '!=', $id)->where('created_at', '>=', $start)->exists()) {
                    throw ValidationException::withMessages(['stock'=>['Ada pergerakan stok setelah Receiving untuk SKU '.$skuId.'. Ulang GR otomatis ditolak agar ledger historis tidak berubah.']]);
                }
                $sumQty = round($skuEntries->sum(fn ($e) => (float) $e['movement']->quantity), 4);
                $sumValue = round($skuEntries->sum(fn ($e) => (float) $e['movement']->total_cost), 2);
                if ((float) $balance->on_hand_qty + 0.0001 < $sumQty || (float) $balance->inventory_value + 0.011 < $sumValue) {
                    throw ValidationException::withMessages(['stock'=>['Saldo SKU '.$skuId.' tidak cukup untuk reversal. Periksa konsumsi/stok terbaru.']]);
                }
                $balances[$skuId] = $balance;
            }
            $cycle = (int) $gr->v5_i13_receive_cycle + 1;
            $oldItems = [];
            foreach ($items as $item) {
                $oldItems[] = ['id'=>(string)$item->id,'sku_id'=>(string)$item->sku_id,
                    'received_qty_base'=>(float)$item->received_qty_base,'not_received_qty_base'=>(float)$item->not_received_qty_base,
                    'received_qty_uom'=>(float)$item->received_qty_uom,'not_received_qty_uom'=>(float)$item->not_received_qty_uom];
            }
            $reversed = [];
            foreach ($bySku as $skuId => $skuEntries) {
                $balance = $balances[$skuId];
                foreach ($skuEntries as $entry) {
                    $movement = $entry['movement'];
                    $qty = round((float) $movement->quantity, 4);
                    $value = round((float) $movement->total_cost, 2);
                    $nextQty = round((float) $balance->on_hand_qty - $qty, 4);
                    $nextValue = round((float) $balance->inventory_value - $value, 2);
                    if ($nextQty < -0.0001 || $nextValue < -0.011) {
                        throw ValidationException::withMessages(['stock'=>['Reversal akan menghasilkan saldo negatif; batalkan.']]);
                    }
                    $nextQty = max(0, $nextQty); $nextValue = max(0, $nextValue);
                    $avg = $nextQty > 0 ? round($nextValue / $nextQty, 4) : 0;
                    $balance->forceFill(['on_hand_qty'=>$nextQty,'inventory_value'=>$nextValue,'average_unit_cost'=>$avg,
                        'last_movement_at'=>now(),'lock_version'=>((int)$balance->lock_version)+1])->save();
                    $reverseId = (string) Str::ulid();
                    InventoryMovement::query()->create([
                        'outlet_id'=>$gr->destination_id,'sku_id'=>$skuId,'movement_type'=>'goods_receipt_reversal',
                        'reference_type'=>'wh_v3_goods_receipt_recheck','reference_id'=>$id,'reference_line_id'=>(string)Str::ulid(),
                        'business_date'=>now('Asia/Jakarta')->toDateString(),'quantity'=>-$qty,
                        'unit_cost'=>(float)$movement->unit_cost,'total_cost'=>-$value,
                        'balance_qty_after'=>$nextQty,'average_cost_after'=>$avg,'inventory_value_after'=>$nextValue,
                        'metadata'=>['v5_i13'=>true,'cycle'=>$cycle,'reversed_movement_id'=>(string)$movement->id,'reason'=>$reason],
                        'created_by_user_id'=>$actorId,
                    ]);
                    $reversed[] = ['movement_id'=>(string)$movement->id,'quantity'=>$qty,'value'=>$value];
                }
            }
            foreach ($items as $item) {
                DB::table('wh_v3_goods_receipt_items')->where('id',$item->id)->update([
                    'received_qty_uom'=>0,'received_qty_base'=>0,'not_received_qty_uom'=>0,'not_received_qty_base'=>0,
                    'notes'=>null,'v5_i13_movement_line_id'=>(string)Str::ulid(),'updated_at'=>now(),
                ]);
            }
            DB::table('wh_v3_goods_receipts')->where('id',$id)->update([
                'status'=>'draft','v5_i13_receive_cycle'=>$cycle,
                'receipt_date'=>null,'received_at'=>null,'receiver_user_id'=>null,
                'receiver_name_snapshot'=>null,'receiver_signed_at'=>null,'outlet_inventory_posted_at'=>null,
                'notes'=>null,'updated_at'=>now(),
            ]);
            DB::table('wh_v3_logistics_events')->insert([
                'id'=>(string)Str::ulid(),'document_type'=>'goods_receipt','document_id'=>$id,
                'event_type'=>'v5_i13_restart','from_status'=>'submitted','to_status'=>'draft',
                'message'=>'GR dibuka ulang untuk koreksi receiving; stok outlet dibalik dengan movement reversal. Alasan: '.$reason,
                'metadata'=>json_encode(['cycle'=>$cycle,'reason'=>$reason,'original_items'=>$oldItems,'reversed_movements'=>$reversed,
                    'delivery_order_id'=>(string)$do->id], JSON_THROW_ON_ERROR),
                'actor_user_id'=>$actorId,'occurred_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
            ]);
            // Original DO remains receiving and Warehouse dispatch OUT is never reverted here.
        }, 5);
        return $this->logistics->goodsReceiptDetail($warehouseId, $id);
    }
}
