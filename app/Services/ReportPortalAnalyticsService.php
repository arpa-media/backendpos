<?php

namespace App\Services;

use App\Support\CanonicalPaymentC02;

use App\Http\Resources\Api\V1\Sales\SaleDetailResource;
use App\Services\CashierAlignedSaleScopeService;
use App\Support\DeliveryNoTaxReadModel;
use App\Support\ReportPortalMarkedScopeVersion;
use App\Support\TransactionDate;
use App\Services\Reporting\ReportHotWindowReadService;
use App\Services\Reporting\ReportExactSaleScopeService;
use App\Models\Sale;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Throwable;

class ReportPortalAnalyticsService
{
    private ?string $contextTimezone = null;

    public function __construct(
        private readonly ReportPortalScopeService $scopeService,
        private readonly CashierAlignedSaleScopeService $cashierAlignedSaleScope,
        private readonly ReportSaleScopeCacheService $reportSaleScopeCache,
        private readonly FinanceNetReadService $financeNetReadService,
        private readonly ReportHotWindowReadService $hotWindowReadService,
        private readonly ReportExactSaleScopeService $exactSaleScopeService,
    ) {
    }


    private function setScopeTimezone(array $scope): void
    {
        $this->contextTimezone = $this->resolveScopeTimezone($scope);
    }

    private function resolveScopeTimezone(array $scope): string
    {
        $defaultTimezone = TransactionDate::normalizeTimezone(config('app.timezone', 'Asia/Jakarta'));
        $allowed = collect($scope['allowed_outlets'] ?? []);
        $selectedOutletId = (string) ($scope['selected_outlet_id'] ?? '');

        if ($selectedOutletId !== '') {
            $selected = $allowed->first(fn ($outlet) => (string) ($outlet['id'] ?? '') === $selectedOutletId);
            if (!empty($selected['timezone'])) {
                return TransactionDate::normalizeTimezone((string) $selected['timezone'], $defaultTimezone);
            }
        }

        if ($allowed->count() === 1 && !empty($allowed->first()['timezone'])) {
            return TransactionDate::normalizeTimezone((string) $allowed->first()['timezone'], $defaultTimezone);
        }

        return $defaultTimezone;
    }

    private function resolveWindow(?string $dateFrom, ?string $dateTo): array
    {
        return TransactionDate::businessDateWindow($dateFrom, $dateTo, $this->contextTimezone ?: config('app.timezone', 'Asia/Jakarta'));
    }

    private function applyDateRange(object $query, string $column, ?string $dateFrom, ?string $dateTo, ?string $saleNumberColumn = null): void
    {
        $saleNumberColumn = $saleNumberColumn ?: preg_replace('/created_at$/', 'sale_number', $column);

        TransactionDate::applyExactBusinessDateScope(
            $query,
            $column,
            $dateFrom,
            $dateTo,
            $this->contextTimezone ?: config('app.timezone', 'Asia/Jakarta'),
            is_string($saleNumberColumn) ? $saleNumberColumn : null
        );
    }

    private function businessDateSqlExpression(string $createdAtColumn, ?string $saleNumberColumn = null, ?string $timezone = null): string
    {
        $resolvedLocalExpr = TransactionDate::resolvedSaleLocalSqlExpression($createdAtColumn, $saleNumberColumn, $timezone);
        $startHour = TransactionDate::businessDayStartHour($timezone);

        if ($startHour <= 0) {
            return $resolvedLocalExpr;
        }

        return "DATE_SUB({$resolvedLocalExpr}, INTERVAL {$startHour} HOUR)";
    }

    private function effectiveScopeOutletIds(array $scope): array
    {
        $selectedOutletId = (string) ($scope['selected_outlet_id'] ?? '');
        if ($selectedOutletId !== '') {
            return [$selectedOutletId];
        }

        $outletIds = array_values(array_unique(array_filter(array_map('strval', $scope['allowed_outlet_ids'] ?? []))));
        sort($outletIds);

        return $outletIds;
    }

    private function resolveEligibleSalesScope(array $scope, array $params): array
    {
        $outletIds = $this->effectiveScopeOutletIds($scope);
        $timezone = (string) ($this->contextTimezone ?: config('app.timezone', 'Asia/Jakarta'));

        if ($outletIds === []) {
            return [
                'scope_key' => 'report-portal:empty',
                'has_rows' => false,
            ];
        }

        $markedOnly = !empty($scope['marked_only']);
        $extraFingerprint = [];
        if ($markedOnly) {
            $extraFingerprint['marked_scope_version'] = ReportPortalMarkedScopeVersion::current();
        }

        // I05: insert the exact cashier-aligned sale scope directly from SQL into
        // report_sale_scope_cache. Previous code hydrated every sale id in PHP and
        // performed a second chunked marking pass, which was costly for 30+ days.
        return $this->cashierAlignedSaleScope->rememberScope(
            $this->reportSaleScopeCache,
            'report-portal.sales-scope',
            $outletIds,
            $params['date_from'] ?? null,
            $params['date_to'] ?? null,
            $timezone,
            $markedOnly,
            20,
            $extraFingerprint
        );
    }

    private function applyCachedSaleScope(QueryBuilder $query, string $saleAlias, array $saleScope, string $cacheAlias = 'rssc'): void
    {
        if (! ($saleScope['has_rows'] ?? false)) {
            $query->whereRaw('1 = 0');
            return;
        }

        $query->join('report_sale_scope_cache as ' . $cacheAlias, function ($join) use ($saleAlias, $cacheAlias, $saleScope) {
            $join->on($cacheAlias . '.sale_id', '=', $saleAlias . '.id')
                ->where($cacheAlias . '.scope_key', '=', (string) ($saleScope['scope_key'] ?? ''))
                ->where($cacheAlias . '.expires_at', '>', now());
        });
    }

    public function reportingStatus(array $scope, array $params): array
    {
        $this->setScopeTimezone($scope);
        $timezone = (string) ($this->contextTimezone ?: config('app.timezone', 'Asia/Jakarta'));

        return $this->hotWindowReadService->readContractStatus(
            $this->effectiveScopeOutletIds($scope),
            $params['date_from'] ?? null,
            $params['date_to'] ?? null,
            $timezone,
        );
    }

    public function detailCacheSource(array $scope, array $params): array
    {
        $this->setScopeTimezone($scope);
        $timezone = (string) ($this->contextTimezone ?: config('app.timezone', 'Asia/Jakarta'));
        $plan = $this->hotWindowReadService->readPlan(
            $params['date_from'] ?? null,
            $params['date_to'] ?? null,
            $timezone,
        );

        if (! empty($plan['preferred_from']) && ! empty($plan['preferred_to'])) {
            return [
                'contract' => 'erp_pos_console_i05_report_portal_detail_cache_v1',
                'consumer_contract' => 'canonical_detail_recent_5_days',
                'read_mode' => 'live_detail',
                'source' => 'sales canonical detail rows',
                'ready' => true,
                'http_backfill' => false,
                'hot_window_days' => ReportHotWindowReadService::MATERIALIZED_FIRST_DAYS,
                'materialized_first_days' => ReportHotWindowReadService::MATERIALIZED_FIRST_DAYS,
                'hot_window_from' => $plan['hot_window_from'] ?? null,
                'hot_window_to' => $plan['hot_window_to'] ?? null,
                'live_date_from' => $plan['preferred_from'] ?? null,
                'live_date_to' => $plan['preferred_to'] ?? null,
                'materialized_date_from' => $plan['historical_from'] ?? null,
                'materialized_date_to' => $plan['historical_to'] ?? null,
            ];
        }

        return [
            'contract' => 'erp_pos_console_i05_report_portal_detail_cache_v1',
            'consumer_contract' => 'canonical_detail_historical',
            'read_mode' => 'materialized',
            'source' => 'sales canonical historical detail rows',
            'ready' => true,
            'http_backfill' => false,
            'materialized_first_days' => ReportHotWindowReadService::MATERIALIZED_FIRST_DAYS,
            'materialized_date_from' => $plan['historical_from'] ?? null,
            'materialized_date_to' => $plan['historical_to'] ?? null,
        ];
    }

    public function dashboard(array $scope, array $params, ?array $reportingSource = null): array
    {
        $this->setScopeTimezone($scope);
        [$from, $to] = $this->resolveRange($params['date_from'] ?? null, $params['date_to'] ?? null);
        $recentLimit = max(1, min(20, (int) ($params['recent_limit'] ?? 5)));
        $topLimit = max(1, min(10, (int) ($params['top_limit'] ?? 5)));
        $outletIds = $this->effectiveScopeOutletIds($scope);
        $timezone = (string) ($this->contextTimezone ?: config('app.timezone', 'Asia/Jakarta'));
        $markedOnly = ! empty($scope['marked_only']);
        $reportingSource ??= $this->hotWindowReadService->readContractStatus(
            $outletIds,
            $params['date_from'] ?? null,
            $params['date_to'] ?? null,
            $timezone,
        );

        $netAdjustments = $this->financeNetReadService->approvedVoidAdjustmentsByOutlet(
            $outletIds,
            $params['date_from'] ?? null,
            $params['date_to'] ?? null,
            $timezone
        );

        if ($outletIds === []) {
            return [
                'scope' => $this->scopeMeta($scope),
                'range' => ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()],
                'metrics' => ['gross_sales' => 0, 'transaction_count' => 0, 'items_sold' => 0, 'avg_ticket' => 0],
                'breakdowns' => ['by_channel' => [], 'by_payment_method_snapshot' => []],
                'top_items' => ['variants' => [], 'products' => []],
                'recent_sales' => ['items' => [], 'meta' => ['limit' => $recentLimit, 'total' => 0]],
                'meta' => ['reporting_source' => $reportingSource],
            ];
        }

        $sales = $this->hotWindowReadService
            ->salesSummaryQuery($outletIds, $from->toDateString(), $to->toDateString(), $timezone)
            ->selectRaw($markedOnly
                ? 'COALESCE(SUM(rdss.marked_trx_count), 0) as trx_count, COALESCE(SUM(rdss.marked_grand_sales), 0) as gross_sales, COALESCE(SUM(rdss.marked_item_qty_sold), 0) as items_sold'
                : 'COALESCE(SUM(rdss.trx_count), 0) as trx_count, COALESCE(SUM(rdss.grand_sales), 0) as gross_sales, COALESCE(SUM(rdss.item_qty_sold), 0) as items_sold')
            ->first();

        $trxCount = (int) ($sales->trx_count ?? 0);
        $grossSales = (int) round((float) ($sales->gross_sales ?? 0));
        $itemsSold = (int) round((float) ($sales->items_sold ?? 0));
        $avgTicket = $trxCount > 0 ? (int) floor($grossSales / $trxCount) : 0;

        $byChannel = $this->hotWindowReadService
            ->channelSummaryQuery($outletIds, $from->toDateString(), $to->toDateString(), $timezone)
            ->selectRaw("COALESCE(NULLIF(rdcs.display_channel, ''), '-') as channel")
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdcs.marked_trx_count), 0) as trx_count' : 'COALESCE(SUM(rdcs.trx_count), 0) as trx_count')
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdcs.marked_gross_sales), 0) as gross_sales' : 'COALESCE(SUM(rdcs.gross_sales), 0) as gross_sales')
            ->groupBy('rdcs.display_channel')
            ->orderByDesc('gross_sales')
            ->get()
            ->map(fn ($row) => [
                'channel' => (string) ($row->channel ?? '-'),
                'trx_count' => (int) ($row->trx_count ?? 0),
                'gross_sales' => (int) round((float) ($row->gross_sales ?? 0)),
            ])->values()->all();

        $byPaymentMethod = $this->hotWindowReadService
            ->paymentSummaryQuery($outletIds, $from->toDateString(), $to->toDateString(), $timezone)
            ->selectRaw("COALESCE(NULLIF(rdps.payment_method_name, ''), '-') as payment_method_name")
            ->selectRaw("COALESCE(NULLIF(rdps.payment_method_type, ''), '') as payment_method_type")
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdps.marked_trx_count), 0) as trx_count' : 'COALESCE(SUM(rdps.trx_count), 0) as trx_count')
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdps.marked_gross_sales), 0) as gross_sales' : 'COALESCE(SUM(rdps.gross_sales), 0) as gross_sales')
            ->groupBy('rdps.payment_method_name', 'rdps.payment_method_type')
            ->orderByDesc('gross_sales')
            ->get()
            ->map(fn ($row) => [
                'payment_method_name' => (string) ($row->payment_method_name ?? '-'),
                'payment_method_type' => (string) ($row->payment_method_type ?? ''),
                'trx_count' => (int) ($row->trx_count ?? 0),
                'gross_sales' => (int) round((float) ($row->gross_sales ?? 0)),
            ])->values()->all();

        $topVariants = $this->hotWindowReadService
            ->variantSummaryQuery($outletIds, $from->toDateString(), $to->toDateString(), null, $timezone)
            ->selectRaw("COALESCE(NULLIF(rdvar.product_name, ''), '-') as product_name")
            ->selectRaw("COALESCE(NULLIF(rdvar.variant_name, ''), '') as variant_name")
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdvar.marked_item_sold), 0) as qty_sold' : 'COALESCE(SUM(rdvar.item_sold), 0) as qty_sold')
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdvar.marked_gross_sales), 0) as revenue' : 'COALESCE(SUM(rdvar.gross_sales), 0) as revenue')
            ->groupBy('rdvar.product_name', 'rdvar.variant_name')
            ->orderByDesc('qty_sold')
            ->orderBy('rdvar.product_name')
            ->limit($topLimit)
            ->get()
            ->map(fn ($row) => [
                'product_name' => (string) ($row->product_name ?? ''),
                'variant_name' => (string) ($row->variant_name ?? ''),
                'qty_sold' => (int) round((float) ($row->qty_sold ?? 0)),
                'revenue' => (int) round((float) ($row->revenue ?? 0)),
            ])->values()->all();

        $topProducts = $this->hotWindowReadService
            ->productSummaryQuery($outletIds, $from->toDateString(), $to->toDateString(), null, $timezone)
            ->selectRaw("COALESCE(NULLIF(rdprod.product_name, ''), '-') as product_name")
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdprod.marked_item_sold), 0) as qty_sold' : 'COALESCE(SUM(rdprod.item_sold), 0) as qty_sold')
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdprod.marked_gross_sales), 0) as revenue' : 'COALESCE(SUM(rdprod.gross_sales), 0) as revenue')
            ->groupBy('rdprod.product_name')
            ->orderByDesc('qty_sold')
            ->orderBy('rdprod.product_name')
            ->limit($topLimit)
            ->get()
            ->map(fn ($row) => [
                'product_name' => (string) ($row->product_name ?? ''),
                'qty_sold' => (int) round((float) ($row->qty_sold ?? 0)),
                'revenue' => (int) round((float) ($row->revenue ?? 0)),
            ])->values()->all();

        $recentSaleIds = $this->exactSaleScopeService->recentSaleIds(
            $outletIds,
            $from->toDateString(),
            $to->toDateString(),
            $timezone,
            $recentLimit,
            $markedOnly,
        );
        $recentRows = $recentSaleIds === [] ? collect() : DB::table('sales as s')
            ->join('outlets as o', 'o.id', '=', 's.outlet_id')
            ->whereIn('s.id', $recentSaleIds)
            ->whereNull('s.deleted_at')
            ->where('s.status', 'PAID')
            ->select([
                's.id as sale_id', 's.outlet_id', 's.sale_number', 's.channel', 's.payment_method_name', 's.payment_method_type',
                's.subtotal', 's.discount_total', 's.service_charge_total', DB::raw('COALESCE(s.grand_total, 0) as grand_total'),
                DB::raw('COALESCE(s.tax_total, 0) as tax_total'), DB::raw('COALESCE(s.rounding_total, 0) as rounding_total'),
                's.paid_total', 's.change_total', 's.marking', 's.created_at', 'o.code as outlet_code', 'o.name as outlet_name', 'o.timezone as outlet_timezone',
                DB::raw("UPPER(COALESCE(s.channel, '')) as display_channel"),
                DB::raw("COALESCE(NULLIF(s.payment_method_name, ''), '-') as payment_method_display"),
            ])
            ->orderByDesc('s.created_at')->orderByDesc('s.id')->get()->keyBy(fn ($row) => (string) $row->sale_id);

        $recentSales = [];
        foreach ($recentSaleIds as $saleId) {
            $row = $recentRows->get((string) $saleId);
            if ($row) $recentSales[] = $this->mapSaleListRow($row);
        }

        $payload = [
            'scope' => $this->scopeMeta($scope),
            'range' => ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()],
            'metrics' => [
                'gross_sales' => $grossSales,
                'transaction_count' => $trxCount,
                'items_sold' => $itemsSold,
                'avg_ticket' => $avgTicket,
            ],
            'breakdowns' => [
                'by_channel' => $byChannel,
                'by_payment_method_snapshot' => $byPaymentMethod,
            ],
            'top_items' => ['variants' => $topVariants, 'products' => $topProducts],
            'recent_sales' => ['items' => $recentSales, 'meta' => ['limit' => $recentLimit, 'total' => count($recentSales)]],
            'meta' => ['reporting_source' => $reportingSource],
        ];

        return $this->financeNetReadService->applyToReportPortalDashboardPayload($payload, $netAdjustments);
    }


    public function summaryCsv(array $scope, array $params): array
    {
        $this->setScopeTimezone($scope);
        [$from, $to] = $this->resolveRange($params['date_from'] ?? null, $params['date_to'] ?? null);
        // ERP-V5-I15: export must use the same exact PAID sale membership as Ledger.
        // Do not read materialized/dashboard totals or rebuild report_sale_scope_cache here.
        $exact = app(\App\Services\Reporting\ReportPortalExactSummaryV5I15::class)
            ->build($scope, $from, $to);
        $metrics = $exact['metrics'];
        $byChannel = $exact['by_channel'];
        $byPayment = $exact['by_payment'];
        $dailyRows = $exact['daily_rows'];

        $csvRows = [];
        $csvRows[] = ['Summary'];
        $csvRows[] = ['Gross Sales', (int) ($metrics['gross_sales'] ?? 0)];
        $csvRows[] = ['Transaction', (int) ($metrics['transaction_count'] ?? 0)];
        $csvRows[] = ['Item Sold', (int) ($metrics['items_sold'] ?? 0)];
        $csvRows[] = ['Avg Ticket', (int) ($metrics['avg_ticket'] ?? 0)];
        $csvRows[] = [];

        $csvRows[] = ['Channel Summary'];
        $csvRows[] = ['Channel', 'Trx', 'Gross'];
        foreach ($byChannel as $row) {
            $csvRows[] = [
                (string) ($row['channel'] ?? ''),
                (int) ($row['trx_count'] ?? 0),
                (int) ($row['gross_sales'] ?? 0),
            ];
        }
        $csvRows[] = [];

        $csvRows[] = ['Payment Method Summary'];
        $csvRows[] = ['Payment Method', 'Trx', 'Gross'];
        foreach ($byPayment as $row) {
            $csvRows[] = [
                (string) (($row['payment_method_name'] ?? '') ?: ($row['payment_method_type'] ?? '-')),
                (int) ($row['trx_count'] ?? 0),
                (int) ($row['gross_sales'] ?? 0),
            ];
        }
        $csvRows[] = [];

        $dailyHeader = [
            'Date',
            'Transaction',
            'Item Sold',
            'Avg Ticket',
            'Gross Sales',
            'Discount',
            'Net Sales',
            'Tax',
            'Rounding',
            'Total Collected',
            'Tunai',
            'Qris BCA',
            'EDC BCA',
            'TF BCA',
            'QRIS BRI',
            'EDC BRI',
            'TF BRI',
            'GoFood',
            'GrabFood',
            'Debit/Card',
        ];
        $csvRows[] = ['Daily Summary'];
        $csvRows[] = $dailyHeader;
        foreach ($dailyRows as $row) {
            $csvRows[] = [
                $row['date'],
                $row['transaction'],
                $row['item_sold'],
                $row['avg_ticket'],
                $row['gross_sales'],
                $row['discount'],
                $row['net_sales'],
                $row['tax'],
                $row['rounding'],
                $row['total_collected'],
                $row['tunai'],
                $row['qris_bca'],
                $row['edc_bca'],
                $row['tf_bca'],
                $row['qris_bri'],
                $row['edc_bri'],
                $row['tf_bri'],
                $row['gofood'],
                $row['grabfood'],
                $row['debit_card'],
            ];
        }

        $handle = fopen('php://temp', 'r+');
        foreach ($csvRows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $csv = stream_get_contents($handle) ?: '';
        fclose($handle);

        // ERP-V5-I15-EXCEL-BOM: UTF-8 BOM makes names readable in Microsoft Excel.
        $csv = "\xEF\xBB\xBF" . $csv;

        return [
            'filename' => sprintf(
                '%s-summary-%s-to-%s.csv',
                str_replace('_', '-', strtolower((string) ($scope['portal_code'] ?? 'omzet-report'))),
                $from->toDateString(),
                $to->toDateString()
            ),
            'content' => $csv,
        ];
    }

    private function dailySummaryRows(array $scope, array $params, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $timezone = (string) ($this->contextTimezone ?: config('app.timezone', 'Asia/Jakarta'));
        $saleScope = $this->resolveEligibleSalesScope($scope, $params);
        $scopeKey = (string) ($saleScope['scope_key'] ?? '');
        $outletIds = $this->effectiveScopeOutletIds($scope);
        $dateExpr = $this->businessDateSqlExpression('s.created_at', 's.sale_number', $timezone);
        $paymentBucketExpr = $this->paymentBucketSqlExpression('s.channel', 's.online_order_source', 's.payment_method_type', 's.payment_method_name');

        $salesRows = collect();
        $itemRows = collect();

        if ($scopeKey !== '' && ($saleScope['has_rows'] ?? false)) {
            $salesQuery = DB::table('sales as s')
                ->joinSub($this->scopeSalesSubquery($scopeKey), 'scope_sales', fn ($join) => $join->on('scope_sales.sale_id', '=', 's.id'))
                ->whereNull('s.deleted_at')
                ->where('s.status', '=', 'PAID')
                ->when(! empty($outletIds), fn ($query) => $query->whereIn('s.outlet_id', $outletIds));

            $this->scopeService->applySalesScope($salesQuery, $scope, 's');

            $salesRows = $salesQuery
                ->selectRaw("DATE({$dateExpr}) as sale_date")
                ->selectRaw('COUNT(*) as transaction')
                ->selectRaw('COALESCE(SUM(s.grand_total),0) as gross_sales')
                ->selectRaw('COALESCE(SUM(s.discount_total),0) as discount')
                ->selectRaw('COALESCE(SUM(s.subtotal - s.discount_total),0) as net_sales')
                ->selectRaw('COALESCE(SUM(s.tax_total),0) as tax')
                ->selectRaw('COALESCE(SUM(s.rounding_total),0) as rounding')
                ->selectRaw('COALESCE(SUM('.CanonicalPaymentC02::saleTotalSql().'),0) as total_collected')
                ->selectRaw("COALESCE(SUM(CASE WHEN {$paymentBucketExpr} = 'tunai' THEN s.grand_total ELSE 0 END),0) as tunai")
                ->selectRaw("COALESCE(SUM(CASE WHEN {$paymentBucketExpr} = 'qris_bca' THEN s.grand_total ELSE 0 END),0) as qris_bca")
                ->selectRaw("COALESCE(SUM(CASE WHEN {$paymentBucketExpr} = 'edc_bca' THEN s.grand_total ELSE 0 END),0) as edc_bca")
                ->selectRaw("COALESCE(SUM(CASE WHEN {$paymentBucketExpr} = 'tf_bca' THEN s.grand_total ELSE 0 END),0) as tf_bca")
                ->selectRaw("COALESCE(SUM(CASE WHEN {$paymentBucketExpr} = 'qris_bri' THEN s.grand_total ELSE 0 END),0) as qris_bri")
                ->selectRaw("COALESCE(SUM(CASE WHEN {$paymentBucketExpr} = 'edc_bri' THEN s.grand_total ELSE 0 END),0) as edc_bri")
                ->selectRaw("COALESCE(SUM(CASE WHEN {$paymentBucketExpr} = 'tf_bri' THEN s.grand_total ELSE 0 END),0) as tf_bri")
                ->selectRaw("COALESCE(SUM(CASE WHEN {$paymentBucketExpr} = 'gofood' THEN s.grand_total ELSE 0 END),0) as gofood")
                ->selectRaw("COALESCE(SUM(CASE WHEN {$paymentBucketExpr} = 'grabfood' THEN s.grand_total ELSE 0 END),0) as grabfood")
                ->selectRaw("COALESCE(SUM(CASE WHEN {$paymentBucketExpr} = 'debit_card' THEN s.grand_total ELSE 0 END),0) as debit_card")
                ->groupBy('sale_date')
                ->orderBy('sale_date')
                ->get()
                ->keyBy(fn ($row) => (string) $row->sale_date);

            $itemDateExpr = $this->businessDateSqlExpression('s.created_at', 's.sale_number', $timezone);
            $itemQuery = DB::table('sale_items as si')
                ->join('sales as s', 's.id', '=', 'si.sale_id')
                ->joinSub($this->scopeSalesSubquery($scopeKey), 'scope_sales', fn ($join) => $join->on('scope_sales.sale_id', '=', 's.id'))
                ->whereNull('si.voided_at')
                ->whereNull('s.deleted_at')
                ->where('s.status', '=', 'PAID')
                ->when(! empty($outletIds), fn ($query) => $query->whereIn('s.outlet_id', $outletIds));

            $this->scopeService->applySalesScope($itemQuery, $scope, 's');

            $itemRows = $itemQuery
                ->selectRaw("DATE({$itemDateExpr}) as sale_date")
                ->selectRaw('COALESCE(SUM(si.qty),0) as item_sold')
                ->groupBy('sale_date')
                ->get()
                ->keyBy(fn ($row) => (string) $row->sale_date);
        }

        $rows = [];
        for ($cursor = $from->startOfDay(); $cursor->lessThanOrEqualTo($to->startOfDay()); $cursor = $cursor->addDay()) {
            $date = $cursor->toDateString();
            $saleRow = $salesRows->get($date);
            $itemRow = $itemRows->get($date);
            $transaction = (int) ($saleRow->transaction ?? 0);
            $grossSales = (int) ($saleRow->gross_sales ?? 0);

            $rows[] = [
                'date' => $date,
                'transaction' => $transaction,
                'item_sold' => (int) ($itemRow->item_sold ?? 0),
                'avg_ticket' => $transaction > 0 ? (int) floor($grossSales / $transaction) : 0,
                'gross_sales' => $grossSales,
                'discount' => (int) ($saleRow->discount ?? 0),
                'net_sales' => (int) ($saleRow->net_sales ?? 0),
                'tax' => (int) ($saleRow->tax ?? 0),
                'rounding' => (int) ($saleRow->rounding ?? 0),
                'total_collected' => (int) ($saleRow->total_collected ?? 0),
                'tunai' => (int) ($saleRow->tunai ?? 0),
                'qris_bca' => (int) ($saleRow->qris_bca ?? 0),
                'edc_bca' => (int) ($saleRow->edc_bca ?? 0),
                'tf_bca' => (int) ($saleRow->tf_bca ?? 0),
                'qris_bri' => (int) ($saleRow->qris_bri ?? 0),
                'edc_bri' => (int) ($saleRow->edc_bri ?? 0),
                'tf_bri' => (int) ($saleRow->tf_bri ?? 0),
                'gofood' => (int) ($saleRow->gofood ?? 0),
                'grabfood' => (int) ($saleRow->grabfood ?? 0),
                'debit_card' => (int) ($saleRow->debit_card ?? 0),
            ];
        }

        return $rows;
    }

    public function ledger(array $scope, array $params): array
    {
        $this->setScopeTimezone($scope);
        return $this->saleListing($scope, $params, max(1, min(100, (int) ($params['per_page'] ?? 10))));
    }

    public function recentSales(array $scope, array $params): array
    {
        $this->setScopeTimezone($scope);
        return $this->saleListing($scope, $params, max(1, min(100, (int) ($params['per_page'] ?? 5))));
    }

    public function itemSold(array $scope, array $params, ?array $reportingSource = null): array
    {
        $this->setScopeTimezone($scope);
        [$from, $to] = $this->resolveRange($params['date_from'] ?? null, $params['date_to'] ?? null);
        $perPage = max(1, min(100, (int) ($params['per_page'] ?? 10)));
        $page = max(1, (int) ($params['page'] ?? 1));
        $outletIds = $this->effectiveScopeOutletIds($scope);
        $timezone = (string) ($this->contextTimezone ?: config('app.timezone', 'Asia/Jakarta'));
        $markedOnly = ! empty($scope['marked_only']);
        $reportingSource ??= $this->hotWindowReadService->readContractStatus($outletIds, $from->toDateString(), $to->toDateString(), $timezone);

        $query = $this->hotWindowReadService
            ->variantSummaryQuery($outletIds, $from->toDateString(), $to->toDateString(), null, $timezone)
            ->selectRaw("COALESCE(NULLIF(rdvar.product_name, ''), '-') as product_name")
            ->selectRaw("COALESCE(NULLIF(rdvar.variant_name, ''), '') as variant_name")
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdvar.marked_item_sold), 0) as qty' : 'COALESCE(SUM(rdvar.item_sold), 0) as qty')
            ->selectRaw($markedOnly
                ? 'CASE WHEN COALESCE(SUM(rdvar.marked_line_count),0) > 0 THEN COALESCE(SUM(rdvar.marked_unit_price_sum),0) / SUM(rdvar.marked_line_count) ELSE 0 END as unit_price'
                : 'CASE WHEN COALESCE(SUM(rdvar.line_count),0) > 0 THEN COALESCE(SUM(rdvar.unit_price_sum),0) / SUM(rdvar.line_count) ELSE 0 END as unit_price')
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdvar.marked_gross_sales), 0) as total' : 'COALESCE(SUM(rdvar.gross_sales), 0) as total')
            ->groupBy('rdvar.product_name', 'rdvar.variant_name')
            ->orderByDesc('qty')->orderBy('rdvar.product_name')->orderBy('rdvar.variant_name');

        $paginator = $this->paginate($query, $perPage, $page);
        $items = collect($paginator->items())->map(fn ($row) => [
            'item' => (string) ($row->product_name ?? ''),
            'variant' => (string) ($row->variant_name ?? ''),
            'qty' => (int) round((float) ($row->qty ?? 0)),
            'unit_price' => (int) round((float) ($row->unit_price ?? 0)),
            'total' => (int) round((float) ($row->total ?? 0)),
        ])->values()->all();

        return [
            'scope' => $this->scopeMeta($scope),
            'range' => ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()],
            'data' => $items,
            'meta' => array_merge($this->paginationMeta($paginator), ['reporting_source' => $reportingSource]),
        ];
    }

    public function itemByProduct(array $scope, array $params, ?array $reportingSource = null): array
    {
        $this->setScopeTimezone($scope);
        [$from, $to] = $this->resolveRange($params['date_from'] ?? null, $params['date_to'] ?? null);
        $perPage = max(1, min(100, (int) ($params['per_page'] ?? 10)));
        $page = max(1, (int) ($params['page'] ?? 1));
        $outletIds = $this->effectiveScopeOutletIds($scope);
        $timezone = (string) ($this->contextTimezone ?: config('app.timezone', 'Asia/Jakarta'));
        $markedOnly = ! empty($scope['marked_only']);
        $reportingSource ??= $this->hotWindowReadService->readContractStatus($outletIds, $from->toDateString(), $to->toDateString(), $timezone);

        $query = $this->hotWindowReadService
            ->productSummaryQuery($outletIds, $from->toDateString(), $to->toDateString(), null, $timezone)
            ->selectRaw("COALESCE(NULLIF(rdprod.product_name, ''), '-') as product_name")
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdprod.marked_item_sold), 0) as qty' : 'COALESCE(SUM(rdprod.item_sold), 0) as qty')
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdprod.marked_gross_sales), 0) as total' : 'COALESCE(SUM(rdprod.gross_sales), 0) as total')
            ->groupBy('rdprod.product_name')->orderByDesc('qty')->orderBy('rdprod.product_name');

        $paginator = $this->paginate($query, $perPage, $page);
        $items = collect($paginator->items())->map(fn ($row) => [
            'product_name' => (string) ($row->product_name ?? ''),
            'qty' => (int) round((float) ($row->qty ?? 0)),
            'total' => (int) round((float) ($row->total ?? 0)),
        ])->values()->all();

        return [
            'scope' => $this->scopeMeta($scope),
            'range' => ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()],
            'data' => $items,
            'meta' => array_merge($this->paginationMeta($paginator), ['reporting_source' => $reportingSource]),
        ];
    }

    public function itemByVariant(array $scope, array $params, ?array $reportingSource = null): array
    {
        $this->setScopeTimezone($scope);
        [$from, $to] = $this->resolveRange($params['date_from'] ?? null, $params['date_to'] ?? null);
        $perPage = max(1, min(100, (int) ($params['per_page'] ?? 10)));
        $page = max(1, (int) ($params['page'] ?? 1));
        $outletIds = $this->effectiveScopeOutletIds($scope);
        $timezone = (string) ($this->contextTimezone ?: config('app.timezone', 'Asia/Jakarta'));
        $markedOnly = ! empty($scope['marked_only']);
        $reportingSource ??= $this->hotWindowReadService->readContractStatus($outletIds, $from->toDateString(), $to->toDateString(), $timezone);

        $query = $this->hotWindowReadService
            ->variantSummaryQuery($outletIds, $from->toDateString(), $to->toDateString(), null, $timezone)
            ->selectRaw("COALESCE(NULLIF(rdvar.product_name, ''), '-') as product_name")
            ->selectRaw("COALESCE(NULLIF(rdvar.variant_name, ''), '') as variant_name")
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdvar.marked_item_sold), 0) as qty' : 'COALESCE(SUM(rdvar.item_sold), 0) as qty')
            ->selectRaw($markedOnly ? 'COALESCE(SUM(rdvar.marked_gross_sales), 0) as total' : 'COALESCE(SUM(rdvar.gross_sales), 0) as total')
            ->groupBy('rdvar.product_name', 'rdvar.variant_name')->orderByDesc('qty')->orderBy('rdvar.product_name')->orderBy('rdvar.variant_name');

        $paginator = $this->paginate($query, $perPage, $page);
        $items = collect($paginator->items())->map(fn ($row) => [
            'product_name' => (string) ($row->product_name ?? ''),
            'variant_name' => (string) ($row->variant_name ?? ''),
            'qty' => (int) round((float) ($row->qty ?? 0)),
            'total' => (int) round((float) ($row->total ?? 0)),
        ])->values()->all();

        return [
            'scope' => $this->scopeMeta($scope),
            'range' => ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()],
            'data' => $items,
            'meta' => array_merge($this->paginationMeta($paginator), ['reporting_source' => $reportingSource]),
        ];
    }

    public function tax(array $scope, array $params): array
    {
        $this->setScopeTimezone($scope);
        [$from, $to] = $this->resolveRange($params['date_from'] ?? null, $params['date_to'] ?? null);
        $perPage = max(1, min(100, (int) ($params['per_page'] ?? 10)));
        $page = max(1, (int) ($params['page'] ?? 1));
        $saleScope = $this->resolveEligibleSalesScope($scope, $params);
        $scopeKey = (string) ($saleScope['scope_key'] ?? '');

        $query = DB::table('sales as s')
            ->joinSub($this->scopeSalesSubquery($scopeKey), 'scope_sales', fn ($join) => $join->on('scope_sales.sale_id', '=', 's.id'))
            ->join('outlets as o', 'o.id', '=', 's.outlet_id')
            ->leftJoinSub($this->paymentSummarySubquery($scopeKey), 'payments', fn ($join) => $join->on('payments.sale_id', '=', 's.id'))
            ->leftJoinSub($this->channelMapSubquery($scopeKey), 'channel_map', fn ($join) => $join->on('channel_map.sale_id', '=', 's.id'))
            ->whereNull('s.deleted_at')
            ->where('s.status', '=', 'PAID');

        $this->scopeService->applySalesScope($query, $scope, 's');

        if (!empty($params['sale_number'])) {
            $query->where('s.sale_number', 'like', '%' . trim((string) $params['sale_number']) . '%');
        }
        if (!empty($params['channel'])) {
            $query->where('s.channel', '=', (string) $params['channel']);
        }
        if (!empty($params['payment_method_name'])) {
            $query->where('s.payment_method_name', '=', (string) $params['payment_method_name']);
        }

        $query
            ->select([
                's.id as sale_id',
                's.sale_number',
                's.channel',
                's.payment_method_name',
                's.payment_method_type',
                DB::raw("COALESCE(s.tax_name_snapshot, 'Tax') as tax_name_snapshot"),
                DB::raw('COALESCE(s.tax_percent_snapshot, 0) as tax_percent_snapshot'),
                DB::raw('COALESCE(s.tax_total, 0) as tax_total'),
                DB::raw('COALESCE(s.grand_total, 0) as grand_total'),
                's.marking',
                's.created_at',
                'o.code as outlet_code',
                'o.name as outlet_name',
                'o.timezone as outlet_timezone',
                DB::raw("COALESCE(NULLIF(channel_map.display_channel, ''), UPPER(COALESCE(s.channel, ''))) as display_channel"),
                DB::raw("COALESCE(NULLIF(payments.payment_method_display, ''), NULLIF(payments.payment_method_names, ''), NULLIF(s.payment_method_name, ''), '-') as payment_method_display"),
            ])
            ->orderByDesc('s.created_at')
            ->orderByDesc('s.id');

        $paginator = $this->paginate($query, $perPage, $page);

        $items = collect($paginator->items())->map(function ($row) {
            $timezone = (string) ($row->outlet_timezone ?? config('app.timezone', 'Asia/Jakarta'));
            $createdAtText = TransactionDate::formatSaleLocal($row->created_at ?? null, $timezone, (string) ($row->sale_number ?? ''));
            return [
                'sale_id' => (string) $row->sale_id,
                'sale_number' => (string) ($row->sale_number ?? ''),
                'outlet_code' => (string) ($row->outlet_code ?? ''),
                'outlet_name' => (string) ($row->outlet_name ?? ''),
                'outlet_timezone' => $timezone,
                'channel' => (string) ($row->display_channel ?? $row->channel ?? '-'),
                'payment_method_name' => (string) ($row->payment_method_display ?? $row->payment_method_name ?? '-'),
                'tax_name' => (string) ($row->tax_name_snapshot ?? 'Tax'),
                'tax_percent' => (int) ($row->tax_percent_snapshot ?? 0),
                'tax_total' => (int) ($row->tax_total ?? 0),
                'grand_total' => (int) ($row->grand_total ?? 0),
                'marking' => (int) ($row->marking ?? 1),
                'created_at' => TransactionDate::toSaleIso($row->created_at ?? null, $timezone, (string) ($row->sale_number ?? '')),
                'created_at_text' => $createdAtText,
                'created_at_time' => $createdAtText ? substr($createdAtText, 11, 5) : '-',
            ];
        })->values()->all();

        return [
            'scope' => $this->scopeMeta($scope),
            'range' => [
                'date_from' => $from->toDateString(),
                'date_to' => $to->toDateString(),
            ],
            'data' => $items,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    public function saleDetail(array $scope, string $saleId, array $params = []): array
    {
        $this->setScopeTimezone($scope);
        $timezone = (string) ($this->contextTimezone ?: config('app.timezone', 'Asia/Jakarta'));
        $outletIds = $this->effectiveScopeOutletIds($scope);
        $markedOnly = ! empty($scope['marked_only']);

        $visible = $this->exactSaleScopeService->saleExists(
            $outletIds,
            $params['date_from'] ?? null,
            $params['date_to'] ?? null,
            $timezone,
            $saleId,
            $markedOnly,
        );

        if (! $visible) {
            return [
                'ok' => false,
                'status' => 404,
                'message' => 'Transaksi tidak ditemukan pada scope report ini.',
                'error_code' => 'REPORT_SALE_NOT_FOUND',
            ];
        }

        $sale = Sale::query()
            ->with(['outlet', 'items.product.category', 'items.addons', 'payments', 'customer', 'cancelRequests'])
            ->where('id', $saleId)
            ->where('status', '=', 'PAID')
            ->whereIn('outlet_id', $scope['allowed_outlet_ids'] ?? []);

        if (!empty($scope['selected_outlet_id'])) {
            $sale->where('outlet_id', '=', $scope['selected_outlet_id']);
        }

        if (!empty($scope['marked_only'])) {
            $sale->whereRaw('COALESCE(CAST(marking AS SIGNED), 0) = 1');
        }

        $sale = $sale->first();

        if (!$sale) {
            return [
                'ok' => false,
                'status' => 404,
                'message' => 'Transaksi tidak ditemukan pada scope report ini.',
                'error_code' => 'REPORT_SALE_NOT_FOUND',
            ];
        }

        return [
            'ok' => true,
            'scope' => $this->scopeMeta($scope),
            'sale' => $this->transformSaleDetail($sale),
        ];
    }


    private function paymentBucketSqlExpression(string $channelColumn, string $onlineOrderSourceColumn, string $paymentMethodTypeColumn, string $paymentMethodNameColumn): string
    {
        $haystack = "LOWER(CONCAT_WS(' ', COALESCE({$channelColumn}, ''), COALESCE({$onlineOrderSourceColumn}, ''), COALESCE({$paymentMethodTypeColumn}, ''), COALESCE({$paymentMethodNameColumn}, '')))";

        return implode(' ', [
            'CASE',
            "WHEN ".CanonicalPaymentC02::typeSql($paymentMethodTypeColumn, "''", $paymentMethodNameColumn)." = 'CASH' THEN 'tunai'",
            "WHEN {$haystack} LIKE '%gofood%' OR {$haystack} LIKE '%go food%' THEN 'gofood'",
            "WHEN {$haystack} LIKE '%grabfood%' OR {$haystack} LIKE '%grab food%' THEN 'grabfood'",
            "WHEN ({$haystack} LIKE '%qris%' OR {$haystack} LIKE '%qr%') AND {$haystack} LIKE '%bca%' THEN 'qris_bca'",
            "WHEN {$haystack} LIKE '%edc%' AND {$haystack} LIKE '%bca%' THEN 'edc_bca'",
            "WHEN ({$haystack} LIKE '%tf%' OR {$haystack} LIKE '%transfer%') AND {$haystack} LIKE '%bca%' THEN 'tf_bca'",
            "WHEN ({$haystack} LIKE '%qris%' OR {$haystack} LIKE '%qr%') AND {$haystack} LIKE '%bri%' THEN 'qris_bri'",
            "WHEN {$haystack} LIKE '%edc%' AND {$haystack} LIKE '%bri%' THEN 'edc_bri'",
            "WHEN ({$haystack} LIKE '%tf%' OR {$haystack} LIKE '%transfer%') AND {$haystack} LIKE '%bri%' THEN 'tf_bri'",
            "WHEN {$haystack} LIKE '%debit%' OR {$haystack} LIKE '%card%' OR {$haystack} LIKE '%credit%' OR {$haystack} LIKE '%kartu%' THEN 'debit_card'",
            "ELSE 'other'",
            'END',
        ]);
    }

    private function saleListing(array $scope, array $params, int $defaultPerPage): array
    {
        [$from, $to] = $this->resolveRange($params['date_from'] ?? null, $params['date_to'] ?? null);
        $perPage = max(1, min(100, (int) ($params['per_page'] ?? $defaultPerPage)));
        $page = max(1, (int) ($params['page'] ?? 1));
        $outletIds = $this->effectiveScopeOutletIds($scope);
        $timezone = (string) ($this->contextTimezone ?: config('app.timezone', 'Asia/Jakarta'));
        $markedOnly = ! empty($scope['marked_only']);
        $exactScope = $this->exactSaleScopeService->scopeQuery(
            $outletIds,
            $from->toDateString(),
            $to->toDateString(),
            $timezone,
            $markedOnly,
        );

        $query = DB::table('sales as s')
            ->joinSub($exactScope, 'scope_sales', fn ($join) => $join->on('scope_sales.sale_id', '=', 's.id'))
            ->join('outlets as o', 'o.id', '=', 's.outlet_id')
            ->whereNull('s.deleted_at')
            ->where('s.status', '=', 'PAID');

        $this->scopeService->applySalesScope($query, $scope, 's');

        if (!empty($params['channel'])) {
            $query->where('s.channel', '=', (string) $params['channel']);
        }
        if (!empty($params['payment_method_name'])) {
            $query->where('s.payment_method_name', '=', (string) $params['payment_method_name']);
        }
        if (!empty($params['sale_number'])) {
            $query->where('s.sale_number', 'like', '%' . trim((string) $params['sale_number']) . '%');
        }

        $query
            ->select([
                's.id as sale_id',
                's.outlet_id',
                's.sale_number',
                's.channel',
                's.online_order_source',
                's.payment_method_name',
                's.payment_method_type',
                's.subtotal',
                's.discount_total',
                's.service_charge_total',
                DB::raw('COALESCE(s.grand_total, 0) as grand_total'),
                DB::raw('COALESCE(s.tax_total, 0) as tax_total'),
                DB::raw('COALESCE(s.rounding_total, 0) as rounding_total'),
                's.paid_total',
                's.change_total',
                's.marking',
                's.created_at',
                'o.code as outlet_code',
                'o.name as outlet_name',
                'o.timezone as outlet_timezone',
                DB::raw("UPPER(COALESCE(s.channel, '')) as display_channel"),
                DB::raw("COALESCE(NULLIF(s.payment_method_name, ''), '-') as payment_method_display"),
            ])
            ->orderByDesc('s.created_at')
            ->orderByDesc('s.id');

        $paginator = $this->paginate($query, $perPage, $page);
        $pageRows = $this->enrichSaleListingRows(collect($paginator->items()));
        $items = $pageRows->map(fn ($row) => $this->mapSaleListRow($row))->values()->all();

        return [
            'scope' => $this->scopeMeta($scope),
            'range' => [
                'date_from' => $from->toDateString(),
                'date_to' => $to->toDateString(),
            ],
            'data' => $items,
            'meta' => $this->paginationMeta($paginator),
        ];
    }

    private function enrichSaleListingRows(\Illuminate\Support\Collection $rows): \Illuminate\Support\Collection
    {
        $saleIds = $rows->pluck('sale_id')->map(fn ($id) => (string) $id)->filter()->unique()->values()->all();
        if ($saleIds === []) {
            return $rows;
        }

        $payments = DB::table('sale_payments as sp')
            ->join('sales as pay_s', 'pay_s.id', '=', 'sp.sale_id')
            ->leftJoin('payment_methods as pm', 'pm.id', '=', 'sp.payment_method_id')
            ->whereIn('sp.sale_id', $saleIds)
            ->selectRaw('sp.sale_id')
            ->selectRaw("GROUP_CONCAT(DISTINCT NULLIF(TRIM(pm.name), '') ORDER BY pm.name SEPARATOR ', ') as payment_method_names")
            ->selectRaw("GROUP_CONCAT(CONCAT(COALESCE(NULLIF(TRIM(pm.name), ''), NULLIF(TRIM(pay_s.payment_method_name), ''), 'Payment'), CASE WHEN ".CanonicalPaymentC02::amountSql('pay_s')." > 0 THEN CONCAT(' (', ".CanonicalPaymentC02::amountSql('pay_s').", ')') ELSE '' END) ORDER BY sp.created_at, sp.id SEPARATOR ', ') as payment_method_display")
            ->groupBy('sp.sale_id')
            ->get()
            ->keyBy(fn ($row) => (string) ($row->sale_id ?? ''));

        $itemChannels = DB::table('sale_items as si')
            ->whereIn('si.sale_id', $saleIds)
            ->whereNull('si.voided_at')
            ->selectRaw('si.sale_id')
            ->selectRaw("GROUP_CONCAT(DISTINCT si.channel ORDER BY FIELD(si.channel, 'DINE_IN', 'TAKEAWAY', 'DELIVERY'), si.channel SEPARATOR ' + ') as channel_display")
            ->groupBy('si.sale_id')
            ->get()
            ->keyBy(fn ($row) => (string) ($row->sale_id ?? ''));

        return $rows->map(function ($row) use ($payments, $itemChannels) {
            $saleId = (string) ($row->sale_id ?? '');
            $payment = $payments->get($saleId);
            $channel = strtoupper(trim((string) ($row->channel ?? '')));
            $onlineSource = trim((string) ($row->online_order_source ?? ''));
            $mixedChannels = trim((string) ($itemChannels->get($saleId)->channel_display ?? ''));

            if ($channel === 'DELIVERY' && $onlineSource !== '') {
                $row->display_channel = strtolower($onlineSource);
            } elseif ($channel === 'MIXED' && $mixedChannels !== '') {
                $row->display_channel = $mixedChannels;
            } else {
                $row->display_channel = $channel;
            }

            $row->payment_method_display = trim((string) ($payment->payment_method_display ?? ''))
                ?: trim((string) ($payment->payment_method_names ?? ''))
                ?: trim((string) ($row->payment_method_name ?? ''))
                ?: '-';

            return $row;
        });
    }

    private function resolveRange(?string $dateFrom, ?string $dateTo): array
    {
        $window = $this->resolveWindow($dateFrom, $dateTo);

        return [$window['requested_from'], $window['requested_to']];
    }

    private function paginate(QueryBuilder $query, int $perPage, int $page): LengthAwarePaginator
    {
        return $query->paginate(perPage: $perPage, page: $page);
    }

    private function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ];
    }

    private function resolvePaymentBreakdown(array $saleScope, array $outletIds): array
    {
        $scopeKey = (string) ($saleScope['scope_key'] ?? '');
        if ($scopeKey === '' || ! ($saleScope['has_rows'] ?? false)) {
            return [];
        }

        $normalizedPaymentRows = DB::table('sale_payments as sp')
            ->joinSub($this->scopeSalesSubquery($scopeKey), 'scope_sales', fn ($join) => $join->on('scope_sales.sale_id', '=', 'sp.sale_id'))
            ->join('sales as s', 's.id', '=', 'sp.sale_id')
            ->leftJoin('payment_methods as pm', 'pm.id', '=', 'sp.payment_method_id')
            ->whereNull('s.deleted_at')
            ->where('s.status', '=', 'PAID')
            ->when(! empty($outletIds), fn ($query) => $query->whereIn('s.outlet_id', $outletIds))
            ->selectRaw("COALESCE(NULLIF(TRIM(pm.name), ''), NULLIF(TRIM(s.payment_method_name), ''), '-') as payment_method_name")
            ->selectRaw(CanonicalPaymentC02::rowTypeSql().' as payment_method_type')
            ->selectRaw(CanonicalPaymentC02::amountSql().' as gross_sales');

        $paymentRows = DB::query()
            ->fromSub($normalizedPaymentRows, 'payment_rows')
            ->selectRaw('payment_method_name')
            ->selectRaw('payment_method_type')
            ->selectRaw('COUNT(*) as trx_count')
            ->selectRaw('COALESCE(SUM(gross_sales), 0) as gross_sales')
            ->groupBy('payment_method_name', 'payment_method_type')
            ->get();

        $normalizedFallbackRows = DB::table('sales as s')
            ->joinSub($this->scopeSalesSubquery($scopeKey), 'scope_sales', fn ($join) => $join->on('scope_sales.sale_id', '=', 's.id'))
            ->whereNull('s.deleted_at')
            ->where('s.status', '=', 'PAID')
            ->when(! empty($outletIds), fn ($query) => $query->whereIn('s.outlet_id', $outletIds))
            ->whereNotExists(function ($exists) {
                $exists->selectRaw('1')
                    ->from('sale_payments as sp_check')
                    ->whereColumn('sp_check.sale_id', 's.id');
            })
            ->selectRaw("COALESCE(NULLIF(TRIM(s.payment_method_name), ''), '-') as payment_method_name")
            ->selectRaw(CanonicalPaymentC02::fallbackTypeSql().' as payment_method_type')
            ->selectRaw('COALESCE(s.grand_total, 0) as gross_sales');

        $fallbackRows = DB::query()
            ->fromSub($normalizedFallbackRows, 'fallback_rows')
            ->selectRaw('payment_method_name')
            ->selectRaw('payment_method_type')
            ->selectRaw('COUNT(*) as trx_count')
            ->selectRaw('COALESCE(SUM(gross_sales), 0) as gross_sales')
            ->groupBy('payment_method_name', 'payment_method_type')
            ->get();

        $rows = [];
        foreach ($paymentRows->concat($fallbackRows) as $row) {
            $key = mb_strtolower((string) ($row->payment_method_name ?? '-')) . '|' . mb_strtolower((string) ($row->payment_method_type ?? ''));
            if (! isset($rows[$key])) {
                $rows[$key] = [
                    'payment_method_name' => (string) ($row->payment_method_name ?? '-'),
                    'payment_method_type' => (string) ($row->payment_method_type ?? ''),
                    'trx_count' => 0,
                    'gross_sales' => 0,
                ];
            }
            $rows[$key]['trx_count'] += (int) ($row->trx_count ?? 0);
            $rows[$key]['gross_sales'] += (int) ($row->gross_sales ?? 0);
        }

        return array_values($rows);
    }

    private function paymentSummarySubquery(string $scopeKey): QueryBuilder
    {
        return DB::table('sale_payments as sp')
            ->joinSub($this->scopeSalesSubquery($scopeKey), 'scope_sales', fn ($join) => $join->on('scope_sales.sale_id', '=', 'sp.sale_id'))
            ->join('sales as s', 's.id', '=', 'sp.sale_id')
            ->leftJoin('payment_methods as pm', 'pm.id', '=', 'sp.payment_method_id')
            ->selectRaw('sp.sale_id')
            ->selectRaw("GROUP_CONCAT(DISTINCT NULLIF(TRIM(pm.name), '') ORDER BY pm.name SEPARATOR ', ') as payment_method_names")
            ->selectRaw("GROUP_CONCAT(CONCAT(COALESCE(NULLIF(TRIM(pm.name), ''), NULLIF(TRIM(s.payment_method_name), ''), 'Payment'), CASE WHEN ".CanonicalPaymentC02::amountSql('s')." > 0 THEN CONCAT(' (', ".CanonicalPaymentC02::amountSql('s').", ')') ELSE '' END) ORDER BY sp.created_at, sp.id SEPARATOR ', ') as payment_method_display")
            ->selectRaw('COUNT(*) as has_payment_rows')
            ->groupBy('sp.sale_id');
    }

    private function channelMapSubquery(string $scopeKey): QueryBuilder
    {
        return DB::table('sales as s1')
            ->joinSub($this->scopeSalesSubquery($scopeKey), 'scope_sales', fn ($join) => $join->on('scope_sales.sale_id', '=', 's1.id'))
            ->leftJoinSub($this->saleItemChannelsSubquery($scopeKey), 'item_channels', fn ($join) => $join->on('item_channels.sale_id', '=', 's1.id'))
            ->selectRaw('s1.id as sale_id')
            ->selectRaw("CASE
                WHEN UPPER(COALESCE(s1.channel, '')) = 'DELIVERY' AND NULLIF(TRIM(COALESCE(s1.online_order_source, '')), '') IS NOT NULL THEN LOWER(TRIM(s1.online_order_source))
                WHEN UPPER(COALESCE(s1.channel, '')) = 'MIXED' AND NULLIF(TRIM(COALESCE(item_channels.channel_display, '')), '') IS NOT NULL THEN item_channels.channel_display
                ELSE UPPER(COALESCE(s1.channel, ''))
            END as display_channel");
    }

    private function saleItemChannelsSubquery(string $scopeKey): QueryBuilder
    {
        return DB::table('sale_items as si')
            ->joinSub($this->scopeSalesSubquery($scopeKey), 'scope_sales', fn ($join) => $join->on('scope_sales.sale_id', '=', 'si.sale_id'))
            ->selectRaw('si.sale_id')
            ->selectRaw("GROUP_CONCAT(DISTINCT si.channel ORDER BY FIELD(si.channel, 'DINE_IN', 'TAKEAWAY', 'DELIVERY'), si.channel SEPARATOR ' + ') as channel_display")
            ->whereNull('si.voided_at')
            ->groupBy('si.sale_id');
    }

    private function scopeSalesSubquery(string $scopeKey): QueryBuilder
    {
        return $this->reportSaleScopeCache->subquery($scopeKey);
    }

    private function normalizeDateTime(mixed $value): ?string
    {
        if (is_string($value)) {
            return str_replace('T', ' ', preg_replace('/\..*$/', '', $value));
        }

        return optional($value)->format('Y-m-d H:i:s');
    }

    private function transformSaleDetail(Sale $sale): array
    {
        try {
            return (new SaleDetailResource($sale))->toArray(request());
        } catch (Throwable $e) {
            report($e);

            $payload = [
                'id' => (string) $sale->id,
                'outlet_id' => (string) $sale->outlet_id,
                'sale_number' => (string) ($sale->sale_number ?? ''),
                'queue_no' => $sale->queue_no ? (string) $sale->queue_no : null,
                'channel' => (string) ($sale->channel ?? '-'),
                'online_order_source' => $sale->online_order_source ? (string) $sale->online_order_source : null,
                'status' => (string) ($sale->status ?? '-'),
                'bill_name' => (string) ($sale->bill_name ?? ''),
                'is_member_customer' => false,
                'print_customer_name' => $sale->bill_name ?: optional($sale->customer)->name ?: null,
                'customer_id' => $sale->customer_id ? (string) $sale->customer_id : null,
                'table_chamber' => $sale->table_chamber ? (string) $sale->table_chamber : null,
                'table_number' => $sale->table_number ? (string) $sale->table_number : null,
                'customer' => $sale->relationLoaded('customer') && $sale->customer ? [
                    'id' => (string) $sale->customer->id,
                    'outlet_id' => (string) ($sale->customer->outlet_id ?? ''),
                    'name' => (string) ($sale->customer->name ?? ''),
                    'phone' => (string) ($sale->customer->phone ?? ''),
                ] : null,
                'cashier_id' => (string) ($sale->cashier_id ?? ''),
                'cashier_name' => (string) ($sale->cashier_name ?? ''),
                'outlet_name' => (string) optional($sale->outlet)->name,
                'outlet_name_snapshot' => (string) (optional($sale->outlet)->name ?? ''),
                'outlet_address' => (string) optional($sale->outlet)->address,
                'outlet' => $sale->relationLoaded('outlet') && $sale->outlet ? [
                    'id' => (string) $sale->outlet->id,
                    'name' => (string) ($sale->outlet->name ?? ''),
                    'address' => (string) ($sale->outlet->address ?? ''),
                    'timezone' => (string) ($sale->outlet->timezone ?? config('app.timezone', 'Asia/Jakarta')),
                ] : null,
                'payment_method_name' => (string) ($sale->payment_method_name ?? '-'),
                'payment_method_type' => (string) ($sale->payment_method_type ?? ''),
                'subtotal' => (int) ($sale->subtotal ?? 0),
                'discount_type' => (string) ($sale->discount_type ?? 'NONE'),
                'discount_value' => (int) ($sale->discount_value ?? 0),
                'discount_amount' => (int) ($sale->discount_amount ?? 0),
                'discount_reason' => $sale->discount_reason,
                'discount_total' => (int) ($sale->discount_total ?? 0),
                'tax_id' => $sale->tax_id ? (string) $sale->tax_id : null,
                'tax_name' => (string) ($sale->tax_name_snapshot ?? 'Tax'),
                'tax_percent' => (int) ($sale->tax_percent_snapshot ?? 0),
                'tax_total' => (int) ($sale->tax_total ?? 0),
                'service_charge_total' => (int) ($sale->service_charge_total ?? 0),
                'total_before_rounding' => max(0, (int) ($sale->grand_total ?? 0) - (int) ($sale->rounding_total ?? 0)),
                'rounding_total' => (int) ($sale->rounding_total ?? 0),
                'grand_total' => (int) ($sale->grand_total ?? 0),
                'paid_total' => (int) ($sale->paid_total ?? 0),
                'change_total' => (int) ($sale->change_total ?? 0),
                'marking' => (int) ($sale->marking ?? 1),
                'note' => $sale->note,
                'items' => $sale->relationLoaded('items') ? $sale->items->map(function ($item) {
                    return [
                        'id' => (string) $item->id,
                        'channel' => (string) ($item->channel ?? ''),
                        'product_id' => (string) ($item->product_id ?? ''),
                        'variant_id' => (string) ($item->variant_id ?? ''),
                        'product_name' => (string) ($item->product_name ?? ''),
                        'variant_name' => (string) ($item->variant_name ?? ''),
                        'category_kind' => (string) ($item->category_kind_snapshot ?? 'OTHER'),
                        'category_name' => (string) optional(optional($item->product)->category)->name,
                        'category_slug' => (string) optional(optional($item->product)->category)->slug,
                        'qty' => (int) ($item->qty ?? 0),
                        'unit_price' => (int) ($item->unit_price ?? 0),
                        'line_total' => (int) ($item->line_total ?? 0),
                        'is_voided' => !is_null($item->voided_at),
                        'voided_at' => optional($item->voided_at)->toISOString(),
                        'voided_by_user_id' => $item->voided_by_user_id ? (string) $item->voided_by_user_id : null,
                        'voided_by_name' => $item->voided_by_name ?: null,
                        'void_reason' => $item->void_reason ?: null,
                        'original_unit_price_before_void' => (int) ($item->original_unit_price_before_void ?? 0),
                        'original_line_total_before_void' => (int) ($item->original_line_total_before_void ?? 0),
                        'note' => $item->note ?? null,
                        'addons' => $item->relationLoaded('addons') ? $item->addons->map(fn ($addon) => [
                            'id' => (string) $addon->id,
                            'addon_id' => $addon->addon_id ? (string) $addon->addon_id : null,
                            'addon_name' => (string) ($addon->addon_name ?? ''),
                            'qty_per_item' => (int) ($addon->qty_per_item ?? 0),
                            'unit_price' => (int) ($addon->unit_price ?? 0),
                            'line_total' => (int) ($addon->line_total ?? 0),
                        ])->values()->all() : [],
                    ];
                })->values()->all() : [],
                'payments' => $sale->relationLoaded('payments') ? $sale->payments->map(fn ($payment) => [
                    'id' => (string) $payment->id,
                    'payment_method_id' => (string) ($payment->payment_method_id ?? ''),
                    'amount' => (int) ($payment->amount ?? 0),
                    'reference' => $payment->reference,
                    'created_at' => optional($payment->created_at)->toISOString(),
                    'updated_at' => optional($payment->updated_at)->toISOString(),
                ])->values()->all() : [],
                'latest_request_type' => null,
                'cancel_requests' => [],
                'created_at' => TransactionDate::toSaleIso(method_exists($sale, 'getRawOriginal') ? $sale->getRawOriginal('created_at') : $sale->created_at, optional($sale->outlet)->timezone, (string) ($sale->sale_number ?? '')),
                'updated_at' => TransactionDate::toSaleIso(method_exists($sale, 'getRawOriginal') ? $sale->getRawOriginal('updated_at') : $sale->updated_at, optional($sale->outlet)->timezone, (string) ($sale->sale_number ?? '')),
                'created_at_text' => TransactionDate::formatSaleLocal(method_exists($sale, 'getRawOriginal') ? $sale->getRawOriginal('created_at') : $sale->created_at, optional($sale->outlet)->timezone, (string) ($sale->sale_number ?? '')),
                'updated_at_text' => TransactionDate::formatSaleLocal(method_exists($sale, 'getRawOriginal') ? $sale->getRawOriginal('updated_at') : $sale->updated_at, optional($sale->outlet)->timezone, (string) ($sale->sale_number ?? '')),
            ];

            return DeliveryNoTaxReadModel::normalizeSaleArray($payload);
        }
    }

    private function mapSaleListRow(object $row): array
    {
        $timezone = (string) ($row->outlet_timezone ?? config('app.timezone', 'Asia/Jakarta'));
        $createdAtText = TransactionDate::formatSaleLocal($row->created_at ?? null, $timezone, (string) ($row->sale_number ?? ''));

        $payload = [
            'sale_id' => (string) ($row->sale_id ?? ''),
            'outlet_id' => (string) ($row->outlet_id ?? ''),
            'sale_number' => (string) ($row->sale_number ?? ''),
            'outlet_code' => (string) ($row->outlet_code ?? ''),
            'outlet_name' => (string) ($row->outlet_name ?? ''),
            'outlet_timezone' => $timezone,
            'channel' => (string) ($row->display_channel ?? $row->channel ?? '-'),
            'payment_method_name' => (string) ($row->payment_method_display ?? $row->payment_method_name ?? '-'),
            'payment_method_type' => (string) ($row->payment_method_type ?? ''),
            'subtotal' => (int) ($row->subtotal ?? 0),
            'discount_total' => (int) ($row->discount_total ?? 0),
            'service_charge_total' => (int) ($row->service_charge_total ?? 0),
            'grand_total' => (int) ($row->grand_total ?? 0),
            'paid_total' => (int) ($row->paid_total ?? 0),
            'change_total' => (int) ($row->change_total ?? 0),
            'marking' => (int) ($row->marking ?? 1),
            'created_at' => TransactionDate::toSaleIso($row->created_at ?? null, $timezone, (string) ($row->sale_number ?? '')),
            'created_at_text' => $createdAtText,
            'created_at_time' => $createdAtText ? substr($createdAtText, 11, 5) : '-',
        ];

        $payload['total'] = (int) ($payload['grand_total'] ?? 0);
        $payload['paid'] = (int) ($payload['paid_total'] ?? 0);
        $payload['change'] = (int) ($payload['change_total'] ?? 0);

        return $payload;
    }

    private function scopeMeta(array $scope): array
    {
        $markedOnly = (bool) ($scope['marked_only'] ?? false);

        return [
            'portal_code' => (string) ($scope['portal_code'] ?? ''),
            'portal_name' => (string) ($scope['portal_name'] ?? ''),
            'mode' => (string) ($scope['mode'] ?? ''),
            'marking_rule' => (string) ($scope['marking_rule'] ?? ''),
            'marked_only' => $markedOnly,
            'marking_filter_value' => $markedOnly ? 1 : null,
            'selected_outlet_id' => $scope['selected_outlet_id'] ?? null,
            'selected_outlet_code' => (string) ($scope['selected_outlet_code'] ?? 'ALL'),
            'selected_outlet_name' => (string) ($scope['selected_outlet_name'] ?? 'ALL'),
            'uses_all_outlets' => (bool) ($scope['uses_all_outlets'] ?? false),
            'allowed_outlets' => $scope['allowed_outlets'] ?? [],
        ];
    }
}
