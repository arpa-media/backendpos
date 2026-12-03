<?php

namespace App\Services\OutletShopping;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * I21: read-only supplier recap for FnB Outlet Shopping.
 *
 * Reconcile against completed PO headers (not GR lines, not request lines).
 * Money stays in MySQL DECIMAL and leaves PHP/JSON as string, no re-rounding.
 */
final class OutletShoppingSupplierRecapService
{
    private const MAX_EXPORT_ROWS = 5000;

    public function index(?string $outletId, array $filters): array
    {
        $grouped = $this->grouped($outletId, $filters);
        $page = (clone $grouped)->orderBy('supplier_name')->orderBy('supplier_id')
            ->paginate($filters['per_page']);
        return [
            'items' => array_map(static fn ($row) => (array) $row, $page->items()),
            'pagination' => [
                'total' => $page->total(), 'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'from' => $page->firstItem(), 'to' => $page->lastItem(),
            ],
            'summary' => $this->summary($outletId, $filters),
            'scope' => ['outlet_id' => $outletId, 'all_outlets' => $outletId === null],
            'definitions' => [
                'date_basis' => 'Tanggal order PO (request_date) dalam periode inklusif, bukan tanggal GR.',
                'status' => 'Hanya Purchase Order berstatus completed.',
                'transaction_count' => 'Satu PO completed dihitung satu transaksi, bukan per baris item atau GR.',
                'nominal' => 'SUM header PO amount_grand_total_idr, termasuk pajak dan ongkir sesudah diskon; tidak dihitung ulang.',
                'unvalued' => 'Jumlah PO completed dengan grand total NULL, dipisahkan untuk audit.',
                'scope' => 'ALL hanya bagi user dengan scope_mode ALL dari middleware backend.',
            ],
        ];
    }

    public function exportXlsx(?string $outletId, array $filters): StreamedResponse
    {
        $result = (clone $this->grouped($outletId, $filters))
            ->orderBy('supplier_name')->orderBy('supplier_id')
            ->limit(self::MAX_EXPORT_ROWS + 1)->get();
        abort_if($result->count() > self::MAX_EXPORT_ROWS, 422,
            'Ekspor maksimal 5.000 supplier. Sempitkan tanggal atau pencarian.');
        $summary = $this->summary($outletId, $filters);
        $file = 'Rekap-Supplier-FNB-'.$filters['date_from'].'-'.$filters['date_to'].'.xlsx';
        return app(OutletShoppingSupplierRecapXlsxService::class)
            ->download($result->all(), $summary, $filters, $outletId, $file);
    }

    private function base(?string $outletId, array $filters): Builder
    {
        $query = DB::table('fnb_os_purchase_orders as po')
            ->where('po.status', 'completed')
            ->whereBetween('po.request_date', [$filters['date_from'], $filters['date_to']]);
        if ($outletId !== null) $query->where('po.outlet_id', $outletId);
        if ($filters['q'] !== '') {
            $term = addcslashes($filters['q'], '%_\\');
            $query->where(static function (Builder $where) use ($term): void {
                $where->where('po.supplier_name_snapshot', 'like', '%'.$term.'%')
                    ->orWhere('po.supplier_id', 'like', '%'.$term.'%');
            });
        }
        return $query;
    }

    private function grouped(?string $outletId, array $filters): Builder
    {
        return $this->base($outletId, $filters)
            ->selectRaw('
                po.supplier_id as supplier_id,
                MAX(po.supplier_name_snapshot) as supplier_name,
                COUNT(*) as po_count,
                COUNT(DISTINCT po.outlet_id) as outlet_count,
                MIN(po.request_date) as first_order_date,
                MAX(po.request_date) as last_order_date,
                COALESCE(SUM(po.amount_subtotal_idr), 0) as subtotal_idr,
                COALESCE(SUM(po.tax_idr), 0) as tax_idr,
                COALESCE(SUM(po.shipping_idr), 0) as shipping_idr,
                COALESCE(SUM(po.discount_idr), 0) as discount_idr,
                COALESCE(SUM(po.amount_grand_total_idr), 0) as total_idr,
                SUM(CASE WHEN po.amount_grand_total_idr IS NULL THEN 1 ELSE 0 END) as unvalued_po_count
            ')->groupBy('po.supplier_id');
    }

    private function summary(?string $outletId, array $filters): array
    {
        $supplierCount = DB::query()
            ->fromSub($this->base($outletId, $filters)
                ->select('po.supplier_id')->groupBy('po.supplier_id'), 'suppliers')
            ->count();

        $totals = $this->base($outletId, $filters)->selectRaw('
            COUNT(*) as po_count,
            COUNT(DISTINCT po.outlet_id) as outlet_count,
            COALESCE(SUM(po.amount_subtotal_idr), 0) as subtotal_idr,
            COALESCE(SUM(po.tax_idr), 0) as tax_idr,
            COALESCE(SUM(po.shipping_idr), 0) as shipping_idr,
            COALESCE(SUM(po.discount_idr), 0) as discount_idr,
            COALESCE(SUM(po.amount_grand_total_idr), 0) as total_idr,
            COALESCE(SUM(CASE WHEN po.amount_grand_total_idr IS NULL THEN 1 ELSE 0 END), 0) as unvalued_po_count
        ')->first();

        return [
            'supplier_count' => $supplierCount,
            'po_count' => (string) $totals->po_count,
            'outlet_count' => (string) $totals->outlet_count,
            'subtotal_idr' => (string) $totals->subtotal_idr,
            'tax_idr' => (string) $totals->tax_idr,
            'shipping_idr' => (string) $totals->shipping_idr,
            'discount_idr' => (string) $totals->discount_idr,
            'total_idr' => (string) $totals->total_idr,
            'unvalued_po_count' => (string) $totals->unvalued_po_count,
        ];
    }
}
