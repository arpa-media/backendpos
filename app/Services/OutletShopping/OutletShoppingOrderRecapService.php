<?php

namespace App\Services\OutletShopping;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * V20-I09: read-only PO recap. Monetary arithmetic stays on MySQL DECIMAL;
 * NO recalculation using cart rounding, outlet stock receipt or floating-point PHP.
 */
class OutletShoppingOrderRecapService
{
    private const CSV_LIMIT = 5000;

    public function index(string $outletId, array $filters): array
    {
        $mode = (string) ($filters['mode'] ?? 'daily');
        $query = $this->reportQuery($outletId, $filters);
        $page = $query->paginate(min(max((int) ($filters['per_page'] ?? 25), 5), 100));
        return [
            'mode' => $mode,
            'items' => array_map(static fn ($row) => (array) $row, $page->items()),
            'pagination' => [
                'total' => $page->total(), 'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'from' => $page->firstItem(), 'to' => $page->lastItem(),
            ],
            'header_totals' => $this->headerSummary($outletId, $filters),
            'definitions' => $this->definitions($filters),
        ];
    }

    public function exportCsv(string $outletId, array $filters): StreamedResponse
    {
        // Bound the export; count before creating a response. Rejections do not stream partial files.
        $rows = $this->reportQuery($outletId, $filters)->limit(self::CSV_LIMIT + 1)->get();
        abort_if($rows->count() > self::CSV_LIMIT, 422,
            'Ekspor melebihi 5.000 baris. Sempitkan rentang tanggal atau filter.');
        $summary = $this->headerSummary($outletId, $filters);
        $mode = (string) ($filters['mode'] ?? 'daily');
        $columns = ['Tanggal Request', 'Outlet', 'Supplier', 'SKU', 'Nama Item',
            'Qty Order', 'Satuan Order', 'Qty Satuan Terkecil', 'Satuan Terkecil',
            'Harga per Satuan Terkecil', 'Harga Actual (Total Item)', 'Jumlah PO', 'Validasi'];
        if ($mode === 'line') {
            array_splice($columns, 3, 0, ['Nomor PO']);
            $columns[count($columns) - 2] = 'Status PO';
        }
        $filename = 'OutletShopping-Rekap-'.$filters['date_from'].'-'.$filters['date_to']
            .'-'.$mode.'.csv';
        return response()->streamDownload(function () use ($rows, $columns, $mode, $summary): void {
            $stream = fopen('php://output', 'wb');
            fwrite($stream, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel on Windows.
            fwrite($stream, "sep=;\r\n");
            fputcsv($stream, $columns, ';', '"', '', "\r\n");
            foreach ($rows as $item) {
                $row = [
                    $item->order_date, $item->outlet_name, $item->supplier_name,
                ];
                if ($mode === 'line') $row[] = $item->po_number;
                array_push($row,
                    $item->sku_code, $item->item_name, $item->qty_order,
                    $item->order_uom, $item->qty_base, $item->base_uom,
                    $this->trimDecimalZeros($item->price_per_base), $item->actual_total_idr,
                    $mode === 'line' ? $item->po_status : $item->po_count,
                    (int) $item->invalid_line_count > 0 ? 'PERLU AUDIT: qty dasar/harga tidak valid' : 'OK');
                // Prevent Excel formula injection when master SKU, supplier or item names are user-controlled.
                fputcsv($stream, array_map([$this, 'excelSafe'], $row), ';', '"', '', "\r\n");
            }
            if ($summary) {
                fputcsv($stream, [], ';', '"', '', "\r\n");
                fputcsv($stream, ['REKONSILIASI HEADER PO', 'NOMINAL IDR'], ';', '"', '', "\r\n");
                foreach ([
                    'PO Completed/Selected' => $summary->po_count,
                    'Subtotal Item' => $summary->subtotal_idr,
                    'Pajak Header' => $summary->tax_idr,
                    'Ongkir Header' => $summary->shipping_idr,
                    'Diskon Header' => $summary->discount_idr,
                    'Grand Total PO' => $summary->grand_total_idr,
                ] as $label => $value) {
                    fputcsv($stream, [$label, (string) $value], ';', '"', '', "\r\n");
                }
            }
            fclose($stream);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * I22: same scoped query, filters, ordering and PO-header reconciliations as
     * index()/CSV. No pagination truncation: all filtered rows up to safe limit.
     */
    public function exportXlsx(string $outletId, array $filters): StreamedResponse
    {
        $rows = $this->reportQuery($outletId, $filters)->limit(self::CSV_LIMIT + 1)->get();
        abort_if($rows->count() > self::CSV_LIMIT, 422,
            'Ekspor XLSX melebihi 5.000 baris. Sempitkan rentang tanggal atau filter.');

        $summary = $this->headerSummary($outletId, $filters);
        $mode = (string) ($filters['mode'] ?? 'daily');
        $filename = 'OutletShopping-Rekap-'.$filters['date_from'].'-'.$filters['date_to']
            .'-'.$mode.'.xlsx';

        return (new OutletShoppingOrderRecapXlsxService())->download(
            $rows->all(), $summary === null ? null : (array) $summary,
            $filters, $outletId, $filename
        );
    }

    private function reportQuery(string $outletId, array $filters): Builder
    {
        $mode = (string) ($filters['mode'] ?? 'daily');
        $query = $this->baseQuery($outletId, $filters);
        if ($mode === 'line') {
            return $query->select([
                'pi.id as id', 'po.id as po_id', 'po.po_number',
                'po.status as po_status', 'po.request_date as order_date',
                'po.outlet_name_snapshot as outlet_name',
                'po.supplier_name_snapshot as supplier_name',
                'pi.sku_id', 'pi.sku_code_snapshot as sku_code',
                'pi.sku_name_snapshot as item_name',
                'pi.approved_qty_uom as qty_order', 'pi.uom_code_snapshot as order_uom',
                'pi.approved_qty_base as qty_base',
                'ri.base_uom_code_snapshot as base_uom',
                'pi.actual_line_total_idr as actual_total_idr',
            ])->selectRaw(
                'CASE WHEN pi.approved_qty_base > 0 AND pi.actual_line_total_idr IS NOT NULL
                 THEN ROUND(pi.actual_line_total_idr / pi.approved_qty_base, 4)
                 ELSE NULL END as price_per_base,
                 CASE WHEN pi.approved_qty_base > 0 AND pi.actual_line_total_idr IS NOT NULL
                 THEN 0 ELSE 1 END as invalid_line_count'
            )->orderBy('po.request_date')->orderBy('po.po_number')
                ->orderBy('pi.line_no')->orderBy('pi.id');
        }

        return $query->selectRaw(implode(', ', [
            'po.request_date as order_date',
            'MAX(po.outlet_name_snapshot) as outlet_name',
            'po.supplier_id as supplier_id',
            'po.supplier_name_snapshot as supplier_name',
            'pi.sku_id as sku_id',
            'pi.uom_id as order_uom_id',
            'pi.sku_code_snapshot as sku_code',
            'pi.sku_name_snapshot as item_name',
            'pi.uom_code_snapshot as order_uom',
            'ri.base_uom_code_snapshot as base_uom',
            'SUM(pi.approved_qty_uom) as qty_order',
            'SUM(pi.approved_qty_base) as qty_base',
            'SUM(pi.actual_line_total_idr) as actual_total_idr',
            'CASE WHEN SUM(CASE WHEN pi.approved_qty_base > 0 AND pi.actual_line_total_idr IS NOT NULL THEN 0 ELSE 1 END) = 0
              THEN ROUND(SUM(pi.actual_line_total_idr) / NULLIF(SUM(pi.approved_qty_base), 0), 4)
              ELSE NULL END as price_per_base',
            'SUM(CASE WHEN pi.approved_qty_base > 0 AND pi.actual_line_total_idr IS NOT NULL THEN 0 ELSE 1 END) as invalid_line_count',
            'COUNT(DISTINCT po.id) as po_count',
        ]))->groupBy([
            'po.request_date', 'po.supplier_id', 'po.supplier_name_snapshot',
            'pi.sku_id', 'pi.sku_code_snapshot', 'pi.sku_name_snapshot',
            'pi.uom_id', 'pi.uom_code_snapshot', 'ri.base_uom_code_snapshot',
        ])->orderBy('po.request_date')->orderBy('pi.sku_name_snapshot')
            ->orderBy('po.supplier_name_snapshot')->orderBy('pi.sku_code_snapshot');
    }

    private function baseQuery(string $outletId, array $filters): Builder
    {
        $q = DB::table('fnb_os_purchase_order_items as pi')
            ->join('fnb_os_purchase_orders as po', 'po.id', '=', 'pi.po_id')
            ->join('fnb_os_request_items as ri', 'ri.id', '=', 'pi.request_item_id')
            ->where('po.outlet_id', $outletId)
            ->where('po.status', (string) ($filters['status'] ?? 'completed'))
            ->whereBetween('po.request_date', [$filters['date_from'], $filters['date_to']]);
        if (! empty($filters['supplier_id'])) $q->where('po.supplier_id', $filters['supplier_id']);
        if (! empty($filters['q'])) {
            $value = addcslashes(trim((string) $filters['q']), '%_\\');
            $q->where(static fn ($query) => $query
                ->where('pi.sku_code_snapshot', 'like', "%{$value}%")
                ->orWhere('pi.sku_name_snapshot', 'like', "%{$value}%")
                ->orWhere('po.po_number', 'like', "%{$value}%")
                ->orWhere('po.supplier_name_snapshot', 'like', "%{$value}%"));
        }
        // Do not silently exclude NULL prices: non-final/invalid data must remain visible for audit.
        return $q;
    }

    /** Totals are counted once per PO, never multiplied by joining with items. */
    private function headerSummary(string $outletId, array $filters): ?object
    {
        if (! empty($filters['q'])) return null; // SKU text query is line-scoped; header totals would be misleading.
        $q = DB::table('fnb_os_purchase_orders as po')
            ->where('po.outlet_id', $outletId)
            ->where('po.status', (string) ($filters['status'] ?? 'completed'))
            ->whereBetween('po.request_date', [$filters['date_from'], $filters['date_to']]);
        if (! empty($filters['supplier_id'])) $q->where('po.supplier_id', $filters['supplier_id']);
        return $q->selectRaw('COUNT(*) as po_count,
            COALESCE(SUM(po.amount_subtotal_idr), 0) as subtotal_idr,
            COALESCE(SUM(po.tax_idr), 0) as tax_idr,
            COALESCE(SUM(po.shipping_idr), 0) as shipping_idr,
            COALESCE(SUM(po.discount_idr), 0) as discount_idr,
            COALESCE(SUM(po.amount_grand_total_idr), 0) as grand_total_idr')->first();
    }

    private function definitions(array $filters): array
    {
        return [
            'date_basis' => 'PO.request_date (tanggal request/order), bukan tanggal GR atau posting Finance',
            'status' => (string) ($filters['status'] ?? 'completed'),
            'qty_order' => 'SUM qty disetujui dalam UoM order pada PO',
            'qty_base' => 'SUM qty dasar dari conversion_factor_snapshot PO',
            'price_per_base' => 'ROUND(SUM actual_line_total_idr / SUM approved_qty_base, 4) di MySQL DECIMAL',
            'actual_total_idr' => 'SUM actual_line_total_idr hasil realisasi I06; tidak menghitung ulang dari price/unit',
            'header_adjustments' => 'Pajak, ongkir, diskon hanya pada header PO dan TIDAK diprorata ke harga item',
            'gr' => 'GR parsial/final adalah penerimaan stok; rekap ini tetap nilai order PO, bukan nilai diterima',
            'finance' => 'Tidak melakukan posting jurnal Finance (I10)',
        ];
    }

    private function excelSafe(mixed $value): string
    {
        $value = (string) ($value ?? '');
        if (preg_match('/^[\s]*[=+@-]/u', $value)) return "'".$value;
        return $value;
    }

    /** Display/export only; never changes DECIMAL math, amounts, or stock valuation. */
    private function trimDecimalZeros(mixed $value): string
    {
        if ($value === null) return '';
        $text = (string) $value;
        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
