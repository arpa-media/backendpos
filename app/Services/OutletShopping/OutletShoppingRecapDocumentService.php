<?php

namespace App\Services\OutletShopping;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Read-only, outlet-scoped PO sources and dossier for V21-I09 Rekap Order. */
final class OutletShoppingRecapDocumentService
{
    public function __construct(private readonly OutletShoppingDocumentChainService $documents)
    {
    }

    public function sources(string $outletId, array $filters): array
    {
        // Equal to ALL dimensions in the original daily GROUP BY: no fuzzy SKU/supplier
        // cross-over, no data leakage when two vendors have similar display names.
        $query = DB::table('fnb_os_purchase_order_items as pi')
            ->join('fnb_os_purchase_orders as po', 'po.id', '=', 'pi.po_id')
            ->join('fnb_os_request_items as ri', 'ri.id', '=', 'pi.request_item_id')
            ->where('po.outlet_id', $outletId)
            ->where('po.status', $filters['status'])
            ->where('po.request_date', $filters['order_date'])
            ->where('po.supplier_id', $filters['supplier_id'])
            ->where('po.supplier_name_snapshot', $filters['supplier_name'])
            ->where('pi.sku_id', $filters['sku_id'])
            ->where('pi.sku_code_snapshot', $filters['sku_code'])
            ->where('pi.sku_name_snapshot', $filters['item_name'])
            ->where('pi.uom_id', $filters['order_uom_id'])
            ->where('pi.uom_code_snapshot', $filters['order_uom'])
            ->select([
                'po.id as po_id', 'po.po_number', 'po.request_date', 'po.status',
                'po.supplier_name_snapshot', 'po.outlet_name_snapshot',
                'po.amount_grand_total_idr',
            ])
            ->selectRaw('SUM(pi.approved_qty_uom) as qty_order, SUM(pi.approved_qty_base) as qty_base,
                SUM(pi.actual_line_total_idr) as actual_total_idr, COUNT(*) as matching_lines')
            ->groupBy('po.id', 'po.po_number', 'po.request_date', 'po.status',
                'po.supplier_name_snapshot', 'po.outlet_name_snapshot', 'po.amount_grand_total_idr')
            ->orderBy('po.po_number')->orderBy('po.id');

        // A blank UOM and a NULL UOM are different GROUP BY keys in MySQL.
        // The old required/cleaned query made such daily recap rows unopenable.
        if ((bool) ($filters['base_uom_is_null'] ?? false)) {
            $query->whereNull('ri.base_uom_code_snapshot');
        } else {
            $query->where('ri.base_uom_code_snapshot', (string) ($filters['base_uom'] ?? ''));
        }
        // Exact same search predicate as OutletShoppingOrderRecapService::baseQuery().
        // Otherwise clicking a filtered daily group could silently show unrelated POs.
        if (trim((string) ($filters['q'] ?? '')) !== '') {
            $value = addcslashes(trim((string) $filters['q']), '%_\\');
            $query->where(static fn ($q) => $q
                ->where('pi.sku_code_snapshot', 'like', "%{$value}%")
                ->orWhere('pi.sku_name_snapshot', 'like', "%{$value}%")
                ->orWhere('po.po_number', 'like', "%{$value}%")
                ->orWhere('po.supplier_name_snapshot', 'like', "%{$value}%"));
        }
        $page = $query->paginate(20);
        return [
            'items' => array_map(static fn ($row) => (array) $row, $page->items()),
            'pagination' => [
                'total' => $page->total(), 'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(), 'last_page' => $page->lastPage(),
            ],
        ];
    }

    public function dossier(string $poId, string $outletId): array
    {
        $chain = $this->documents->chain($poId, $outletId); // findPo always checks outlet.
        $grId = $chain['goods_receipt']['id'] ?? null;
        $poFinance = DB::table('fnb_os_po_finance_outbox')
            ->where('po_id', $poId)->where('outlet_id', $outletId)
            ->first(['id', 'status', 'finance_journal_id', 'posted_at']);
        $grFinance = $grId ? DB::table('fnb_os_gr_finance_outbox')
            ->where('gr_id', $grId)->where('outlet_id', $outletId)
            ->first(['id', 'status', 'finance_journal_id', 'posted_at']) : null;

        $payments = [];
        $postedPaid = '0.00';
        // Payment evidence/reference and paid value are Finance data, not granted
        // by the more general Order Recap View permission alone.
        if (Schema::hasTable('fnb_os_finance_payments')
            && request()->user()?->can('outlet_shopping.finance.view')) {
            $payments = DB::table('fnb_os_finance_payments')
                ->where('po_id', $poId)->where('outlet_id', $outletId)
                ->orderBy('payment_date')->orderBy('id')
                ->get(['id', 'payment_date', 'payment_reference', 'amount_idr', 'status'])
                ->map(static fn ($row) => (array) $row)->all();
            $paidRow = DB::table('fnb_os_finance_payments')
                ->where('po_id', $poId)->where('outlet_id', $outletId)
                ->where('status', 'posted')->selectRaw('COALESCE(SUM(amount_idr), 0) as paid')
                ->first();
            $postedPaid = (string) ($paidRow->paid ?? '0.00');
        }

        $staged = [];
        if ($grId && Schema::hasTable('fnb_os_receiving_batches')) {
            $batches = DB::table('fnb_os_receiving_batches')
                ->where('gr_id', $grId)->where('outlet_id', $outletId)
                ->orderBy('batch_no')->get(['id', 'batch_no', 'receipt_date', 'mode', 'created_at']);
            $ids = $batches->pluck('id')->all();
            $items = $ids === [] ? collect() : DB::table('fnb_os_receiving_batch_items as bi')
                ->join('fnb_os_goods_receipt_items as gi', 'gi.id', '=', 'bi.gr_item_id')
                ->join('fnb_os_purchase_order_items as pi', 'pi.id', '=', 'gi.po_item_id')
                ->whereIn('bi.batch_id', $ids)->orderBy('pi.line_no')
                ->get(['bi.batch_id', 'bi.gr_item_id', 'bi.qty_delta_uom', 'bi.short_reason',
                    'pi.sku_code_snapshot', 'pi.sku_name_snapshot'])->groupBy('batch_id');
            $staged = $batches->map(static function ($batch) use ($items): array {
                return [...((array) $batch), 'items' => ($items->get($batch->id) ?? collect())
                    ->map(static fn ($item) => (array) $item)->values()->all()];
            })->all();
        }
        return [...$chain,
            'finance' => ['po' => $poFinance ? (array) $poFinance : null,
                'gr' => $grFinance ? (array) $grFinance : null,
                'payments' => $payments, 'posted_paid_idr' => $postedPaid],
            'staged_receiving_batches' => $staged,
        ];
    }

    public function document(string $poId, string $outletId, string $kind, ?int $version): array
    {
        return $this->documents->render($poId, $outletId, $kind, $version);
    }

    public function attachment(string $poId, string $outletId, string $kind,
        string $fileId, bool $download): StreamedResponse
    {
        return $this->documents->attachment($poId, $outletId, $kind, $fileId, $download);
    }
}
