<?php

namespace App\Services\OutletShopping;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Snapshot-based, outlet-scoped, bounded suggestions. No master-data full load. */
final class OutletShoppingItemSupplierRecapOptionsI10Service
{
    private const PAGE_SIZE = 20;

    public function search(?string $outletId, array $filters): array
    {
        $type = $filters['type'];
        $term = addcslashes($filters['term'], '%_\\');
        $like = '%'.$term.'%';

        if ($type === 'supplier') {
            $query = DB::table('fnb_os_purchase_orders as po');
            $this->restrictOrders($query, $outletId, $filters);
            if ($filters['sku_id'] !== '') {
                $skuId = $filters['sku_id'];
                $query->whereExists(static function (Builder $sub) use ($skuId): void {
                    $sub->selectRaw('1')->from('fnb_os_purchase_order_items as pi')
                        ->whereColumn('pi.po_id', 'po.id')->where('pi.sku_id', $skuId);
                });
            }
            $query->where(static fn (Builder $q) => $q
                ->where('po.supplier_name_snapshot', 'like', $like)
                ->orWhere('po.supplier_id', 'like', $like))
                ->select('po.supplier_id as id')
                ->selectRaw('MAX(po.supplier_name_snapshot) as name')
                ->groupBy('po.supplier_id')
                ->orderBy('name')->orderBy('id');
        } else {
            $query = DB::table('fnb_os_purchase_orders as po')
                ->join('fnb_os_purchase_order_items as pi', 'pi.po_id', '=', 'po.id');
            $this->restrictOrders($query, $outletId, $filters);
            if ($filters['supplier_id'] !== '') $query->where('po.supplier_id', $filters['supplier_id']);
            $query->where(static fn (Builder $q) => $q
                ->where('pi.sku_name_snapshot', 'like', $like)
                ->orWhere('pi.sku_code_snapshot', 'like', $like))
                ->select('pi.sku_id as id')
                ->selectRaw('MAX(pi.sku_name_snapshot) as name, MAX(pi.sku_code_snapshot) as code')
                ->groupBy('pi.sku_id')
                ->orderBy('name')->orderBy('id');
        }

        // simplePaginate avoids an expensive full COUNT(*) on large PO history.
        $page = $query->simplePaginate(self::PAGE_SIZE, ['*'], 'page', $filters['page']);
        $items = array_map(static fn ($row): array => [
            'id' => (string) $row->id,
            'label' => (string) $row->name,
            'code' => $type === 'item' ? (string) ($row->code ?? '') : '',
        ], $page->items());

        return [
            'items' => $items,
            'pagination' => [
                'page' => $page->currentPage(),
                'per_page' => self::PAGE_SIZE,
                'has_more' => $page->hasMorePages(),
            ],
        ];
    }

    private function restrictOrders(Builder $query, ?string $outletId, array $filters): void
    {
        $query->whereBetween('po.request_date', [$filters['date_from'], $filters['date_to']]);
        if ($outletId !== null) {
            $query->where('po.outlet_id', $outletId);
        } else {
            // Same ALL interpretation as the read-only report: physical outlets only.
            $query->whereIn('po.outlet_id', DB::table('outlets')
                ->select('id')->where('type', 'outlet'));
        }
        if ($filters['status'] !== 'all') $query->where('po.status', $filters['status']);
    }
}
