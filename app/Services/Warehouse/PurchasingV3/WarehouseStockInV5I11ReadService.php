<?php

namespace App\Services\Warehouse\PurchasingV3;

use Illuminate\Support\Facades\DB;

/** ERP V5 I11: scoped Stock In read model, intentionally bypassing large PO dossiers. */
final class WarehouseStockInV5I11ReadService
{
    public function __construct(private readonly WarehouseStockInV13I18Service $lifecycle) {}

    public function queue(string $warehouseId, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(50, max(5, (int) ($filters['per_page'] ?? 25)));
        $query = DB::table('wh_supplier_purchase_orders as po')
            ->leftJoin('wh_purchase_requests as pr', 'pr.id', '=', 'po.purchase_request_id')
            ->leftJoin('pur_supplier_sources as s', 's.id', '=', 'po.supplier_source_id')
            ->where('po.warehouse_id', $warehouseId)
            // No po.* / document_snapshot / invoices / dossier payload here.
            ->select([
                'po.id', 'po.po_number', 'po.status', 'po.flow_version',
                'po.estimated_total', 'po.actual_total', 'po.created_at',
                'po.supplier_source_id', 'pr.pr_number',
                's.code as supplier_code', 's.name as supplier_name',
            ])
            ->selectSub(fn ($q) => $q->from('wh_supplier_purchase_order_items')
                ->whereColumn('purchase_order_id', 'po.id')->selectRaw('COUNT(*)'), 'item_count');
        if (!empty($filters['status'])) {
            $query->where('po.status', $filters['status']);
        }
        if (trim((string) ($filters['q'] ?? '')) !== '') {
            $term = '%'.trim((string) $filters['q']).'%';
            $query->where(fn ($q) => $q->where('po.po_number', 'like', $term)
                ->orWhere('pr.pr_number', 'like', $term)->orWhere('s.name', 'like', $term));
        }
        // simplePaginate does not execute a costly total COUNT on growing PO history.
        // Existing index: wh_supplier_po_wh_status_idx (warehouse_id,status,created_at).
        $result = $query->orderByDesc('po.created_at')->orderByDesc('po.id')
            ->simplePaginate($perPage, ['*'], 'page', $page);
        $items = collect($result->items())->map(fn ($po) => [
            'id' => (string) $po->id,
            'po_number' => (string) $po->po_number,
            'pr_number' => (string) ($po->pr_number ?? ''),
            'status' => (string) $po->status,
            'flow_version' => (int) ($po->flow_version ?? 2),
            'is_legacy' => (int) ($po->flow_version ?? 2) !== 3,
            'supplier' => [
                'id' => (string) $po->supplier_source_id,
                'code' => $po->supplier_code,
                'name' => $po->supplier_name,
            ],
            'item_count' => (int) $po->item_count,
            'actual_total' => (float) $po->actual_total,
            'approved_total' => (float) $po->estimated_total,
        ])->all();

        return [
            'items' => $items,
            'pagination' => [
                'current_page' => $result->currentPage(),
                'per_page' => $perPage,
                'has_more' => $result->hasMorePages(),
            ],
        ];
    }

    public function detail(string $poId, string $warehouseId): array
    {
        $po = DB::table('wh_supplier_purchase_orders')
            ->where('id', $poId)->where('warehouse_id', $warehouseId)
            ->first(['id', 'po_number', 'status', 'flow_version']);
        if (!$po) abort(404);
        $stockIn = DB::table('wh_stock_ins')->where('purchase_order_id', $poId)
            ->where('warehouse_id', $warehouseId)
            ->first(['id', 'stock_in_number', 'status', 'ledger_posting_id']);

        // Keep canonical I18 quantities/status rules; do not duplicate their calculations.
        $progress = $this->lifecycle->progress($poId, $warehouseId);
        $storages = [];
        if ($po->status === 'stock_in_prepare' && !$stockIn?->ledger_posting_id
            && in_array($progress['status'] ?? '', ['PARTIAL', 'NOT_STARTED'], true)) {
            $storages = DB::table('wh_storages')
                ->where('warehouse_id', $warehouseId)->where('is_active', 1)->whereNull('deleted_at')
                ->orderBy('code')->get(['id','code','name'])->map(fn ($s) => [
                    'id' => (string) $s->id,
                    'code' => (string) $s->code,
                    'name' => (string) $s->name,
                ])->all();
        }
        return [
            'order' => [
                'id' => (string) $po->id,
                'po_number' => (string) $po->po_number,
                'status' => (string) $po->status,
                'is_legacy' => (int) ($po->flow_version ?? 2) !== 3,
                'stock_in' => $stockIn ? [
                    'stock_in_number' => (string) $stockIn->stock_in_number,
                    'ledger_posting_id' => $stockIn->ledger_posting_id,
                ] : null,
            ],
            'progress' => $progress,
            'options' => ['storages' => $storages],
        ];
    }
}
