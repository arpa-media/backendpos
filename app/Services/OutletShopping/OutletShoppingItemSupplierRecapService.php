<?php

namespace App\Services\OutletShopping;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Read-only PO item monitoring. Only completed GR contributes received quantity. */
final class OutletShoppingItemSupplierRecapService
{
    private const EXPORT_LIMIT = 5000;

    public function index(?string $outletId, array $filters): array
    {
        $page = $this->report($outletId, $filters)
            ->paginate($filters['per_page']);

        return [
            'mode' => $filters['mode'],
            'items' => array_map(static fn ($row): array => (array) $row, $page->items()),
            'pagination' => [
                'total' => $page->total(),
                'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
            'summary' => $this->totals($outletId, $filters),
            'scope' => ['outlet_id' => $outletId, 'all_outlets' => $outletId === null],
            'definitions' => [
                'date_basis' => 'Tanggal request PO, awal dan akhir inklusif.',
                'grouping' => 'Ringkasan dikelompokkan per outlet, supplier, SKU, satuan, dan status PO; mode detail menampilkan satu baris per item PO.',
                'received' => 'Qty diterima hanya dari Goods Receipt berstatus completed; draft, receiving parsial, dan staging tidak dihitung.',
                'nominal' => 'Harga aktual item berdasarkan snapshot actual_line_total_idr (tanpa pajak, ongkir, atau diskon header). NULL tidak dianggap nol.',
                'scope' => 'Semua Outlet hanya jika middleware mengotorisasi ALL dan hanya mencakup outlet fisik; user ONE dibatasi outlet terotorisasi.',
            ],
        ];
    }

    public function exportXlsx(?string $outletId, array $filters): StreamedResponse
    {
        $rows = $this->report($outletId, $filters)->limit(self::EXPORT_LIMIT + 1)->get();
        abort_if($rows->count() > self::EXPORT_LIMIT, 422,
            'Ekspor melebihi 5.000 baris. Persempit filter tanggal, supplier atau item.');

        return app(OutletShoppingItemSupplierRecapXlsxService::class)->download(
            $rows->all(), $this->totals($outletId, $filters), $filters, $outletId,
            'Rekap-Item-Supplier-FNB-'.$filters['date_from'].'-'.$filters['date_to'].'.xlsx'
        );
    }

    private function base(?string $outletId, array $filters): Builder
    {
        // gi.po_item_id is UNIQUE, therefore its LEFT JOIN cannot multiply PO quantities.
        // Receiving staging is intentionally excluded: it is not posted stock/GR yet.
        $query = DB::table('fnb_os_purchase_orders as po')
            ->join('fnb_os_purchase_order_items as pi', 'pi.po_id', '=', 'po.id')
            ->leftJoin('fnb_os_goods_receipt_items as gi', 'gi.po_item_id', '=', 'pi.id')
            ->leftJoin('fnb_os_goods_receipts as gr', static function (JoinClause $join): void {
                $join->on('gr.id', '=', 'gi.gr_id')->where('gr.status', '=', 'completed');
            })
            ->whereBetween('po.request_date', [$filters['date_from'], $filters['date_to']]);

        if ($outletId !== null) {
            $query->where('po.outlet_id', $outletId);
        } else {
            // Match the existing FnB Purchase Order list: ALL = physical outlets only.
            $query->whereIn('po.outlet_id', DB::table('outlets')->select('id')->where('type', 'outlet'));
        }
        if ($filters['status'] !== 'all') $query->where('po.status', $filters['status']);
        if ($filters['supplier_id'] !== '') $query->where('po.supplier_id', $filters['supplier_id']);
        // I10: item selection uses stable SKU identity from historical PO lines.
        // Applied to both report and totals; export reuses this same base query.
        if (($filters['sku_id'] ?? '') !== '') $query->where('pi.sku_id', $filters['sku_id']);
        if ($filters['q'] !== '') {
            $term = addcslashes($filters['q'], '%_\\');
            $query->where(static fn (Builder $where) => $where
                ->where('pi.sku_code_snapshot', 'like', '%'.$term.'%')
                ->orWhere('pi.sku_name_snapshot', 'like', '%'.$term.'%')
                ->orWhere('po.supplier_name_snapshot', 'like', '%'.$term.'%')
                ->orWhere('po.po_number', 'like', '%'.$term.'%'));
        }
        return $query;
    }

    private function report(?string $outletId, array $filters): Builder
    {
        $query = $this->base($outletId, $filters);
        if ($filters['mode'] === 'detail') {
            return $query->select([
                'pi.id as id', 'po.id as po_id', 'po.po_number',
                'po.request_date as order_date', 'po.status as po_status',
                'po.outlet_id', 'po.outlet_name_snapshot as outlet_name',
                'po.supplier_id', 'po.supplier_name_snapshot as supplier_name',
                'pi.sku_id', 'pi.sku_code_snapshot as sku_code',
                'pi.sku_name_snapshot as item_name', 'pi.uom_id',
                'pi.uom_code_snapshot as order_uom',
                'pi.approved_qty_uom as qty_order',
                'pi.actual_line_total_idr as actual_total_idr',
            ])->selectRaw('CASE WHEN gr.id IS NOT NULL THEN COALESCE(gi.qty_received_uom, 0) ELSE 0 END as qty_received')
                ->selectRaw('CASE WHEN pi.actual_line_total_idr IS NULL THEN 1 ELSE 0 END as unpriced_lines')
                ->selectRaw('1 as po_count')
                ->orderBy('po.supplier_name_snapshot')
                ->orderBy('pi.sku_name_snapshot')->orderBy('po.request_date')
                ->orderBy('po.po_number')->orderBy('pi.line_no')->orderBy('pi.id');
        }

        return $query->selectRaw(implode(', ', [
            'po.outlet_id as outlet_id',
            'po.outlet_name_snapshot as outlet_name',
            'po.supplier_id as supplier_id',
            'po.supplier_name_snapshot as supplier_name',
            'pi.sku_id as sku_id',
            'pi.sku_code_snapshot as sku_code',
            'pi.sku_name_snapshot as item_name',
            'pi.uom_id as uom_id',
            'pi.uom_code_snapshot as order_uom',
            'po.status as po_status',
            'MIN(po.request_date) as first_order_date',
            'MAX(po.request_date) as last_order_date',
            'COUNT(DISTINCT po.id) as po_count',
            'COUNT(pi.id) as line_count',
            'SUM(pi.approved_qty_uom) as qty_order',
            'SUM(CASE WHEN gr.id IS NOT NULL THEN COALESCE(gi.qty_received_uom, 0) ELSE 0 END) as qty_received',
            'SUM(pi.actual_line_total_idr) as actual_total_idr',
            'SUM(CASE WHEN pi.actual_line_total_idr IS NULL THEN 1 ELSE 0 END) as unpriced_lines',
        ]))->groupBy([
            'po.outlet_id', 'po.outlet_name_snapshot',
            'po.supplier_id', 'po.supplier_name_snapshot',
            'pi.sku_id', 'pi.sku_code_snapshot', 'pi.sku_name_snapshot',
            'pi.uom_id', 'pi.uom_code_snapshot', 'po.status',
        ])->orderBy('po.supplier_name_snapshot')->orderBy('pi.sku_name_snapshot')
            ->orderBy('po.outlet_name_snapshot')->orderBy('po.status')
            ->orderBy('pi.sku_code_snapshot');
    }

    private function totals(?string $outletId, array $filters): array
    {
        $totals = $this->base($outletId, $filters)->selectRaw('
            COUNT(DISTINCT po.id) as po_count,
            COUNT(DISTINCT po.supplier_id) as supplier_count,
            COUNT(DISTINCT pi.sku_id) as sku_count,
            COUNT(DISTINCT po.outlet_id) as outlet_count,
            COUNT(pi.id) as line_count,
            COALESCE(SUM(pi.approved_qty_uom), 0) as qty_order_mixed_uom,
            SUM(pi.actual_line_total_idr) as actual_total_idr,
            SUM(CASE WHEN pi.actual_line_total_idr IS NULL THEN 1 ELSE 0 END) as unpriced_lines
        ')->first();

        return [
            'po_count' => (string) ($totals->po_count ?? 0),
            'supplier_count' => (string) ($totals->supplier_count ?? 0),
            'sku_count' => (string) ($totals->sku_count ?? 0),
            'outlet_count' => (string) ($totals->outlet_count ?? 0),
            'line_count' => (string) ($totals->line_count ?? 0),
            'actual_total_idr' => $totals->actual_total_idr === null ? null : (string) $totals->actual_total_idr,
            'unpriced_lines' => (string) ($totals->unpriced_lines ?? 0),
        ];
    }
}
