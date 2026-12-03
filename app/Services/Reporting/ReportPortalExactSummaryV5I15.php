<?php

namespace App\Services\Reporting;

use App\Services\ReportPortalScopeService;
use App\Support\TransactionDate;
use App\Support\CanonicalPaymentC02;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * I15: Export-only exact read model. It uses the same PAID sale membership as
 * ReportPortalAnalyticsService::saleListing (Ledger), not the independently
 * materialized report_sale_business_dates/report_sale_scope_cache membership.
 * No cache/coverage writes and no HTTP historical backfill.
 */
final class ReportPortalExactSummaryV5I15
{
    public function __construct(
        private readonly ReportExactSaleScopeService $exactSaleScope,
        private readonly ReportPortalScopeService $scopeService,
    ) {
    }

    public function build(array $scope, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $result = new ReportPortalSummaryAccumulatorV5I15();
        $outlets = $this->authorizedOutletTimezones($scope);
        $markedOnly = !empty($scope['marked_only']);

        foreach ($outlets as $timezone => $outletIds) {
            // The exact Ledger scope always reads sales directly, with indexed
            // date prefilter + canonical business-date validation per timezone.
            $memberSales = $this->exactSaleScope->scopeQuery(
                $outletIds, $from->toDateString(), $to->toDateString(), $timezone, $markedOnly
            );

            $resolved = TransactionDate::resolvedSaleLocalSqlExpression('s.created_at', 's.sale_number', $timezone);
            $startHour = TransactionDate::businessDayStartHour($timezone);
            $businessDateExpr = $startHour > 0
                ? "DATE(DATE_SUB({$resolved}, INTERVAL {$startHour} HOUR))"
                : "DATE({$resolved})";

            $salesQuery = DB::table('sales as s')
                ->joinSub($memberSales, 'i15_scope', fn ($join) => $join->on('i15_scope.sale_id', '=', 's.id'))
                ->whereIn('s.outlet_id', $outletIds)
                ->whereNull('s.deleted_at')
                ->where('s.status', '=', 'PAID');
            $this->scopeService->applySalesScope($salesQuery, $scope, 's');

            $saleRows = (clone $salesQuery)
                ->selectRaw("{$businessDateExpr} as business_date")
                ->selectRaw("COALESCE(NULLIF(s.channel, ''), '-') as channel_name")
                ->selectRaw('COUNT(*) as transaction')
                ->selectRaw('COALESCE(SUM(s.grand_total), 0) as gross_sales')
                ->selectRaw('COALESCE(SUM(s.discount_total), 0) as discount')
                ->selectRaw('COALESCE(SUM(COALESCE(s.subtotal, 0) - COALESCE(s.discount_total, 0)), 0) as net_sales')
                ->selectRaw('COALESCE(SUM(s.tax_total), 0) as tax')
                ->selectRaw('COALESCE(SUM(s.rounding_total), 0) as rounding')
                ->groupBy('business_date', 'channel_name')
                ->get();

            foreach ($saleRows as $saleRow) {
                $result->addSaleAggregate($saleRow, false);
            }

            // C02: use the same exact sale membership, but aggregate tender rows independently.
            $paymentType = CanonicalPaymentC02::rowTypeSql();
            $paymentName = CanonicalPaymentC02::nameSql();
            $bucketExpr = $this->paymentBucketExpression($paymentType, $paymentName);
            $paymentRows = (clone $salesQuery)
                ->leftJoin('sale_payments as sp', 'sp.sale_id', '=', 's.id')
                ->leftJoin('payment_methods as pm', 'pm.id', '=', 'sp.payment_method_id')
                ->selectRaw("{$businessDateExpr} as business_date")
                ->selectRaw("{$paymentName} as payment_name")
                ->selectRaw("{$paymentType} as payment_type")
                ->selectRaw("{$bucketExpr} as payment_bucket")
                ->selectRaw('COUNT(*) as transaction')
                ->selectRaw('COALESCE(SUM('.CanonicalPaymentC02::amountSql().'), 0) as payment_amount')
                ->groupBy('business_date', 'payment_name', 'payment_type', 'payment_bucket')
                ->get();
            foreach ($paymentRows as $paymentRow) $result->addPaymentAggregate($paymentRow);

            // Match Ledger's exact sale set. Joining directly to sale_items
            // avoids reading an outdated item/materialization index.
            $itemQuery = DB::table('sale_items as si')
                ->join('sales as s', 's.id', '=', 'si.sale_id')
                ->joinSub($memberSales, 'i15_scope', fn ($join) => $join->on('i15_scope.sale_id', '=', 's.id'))
                ->whereIn('s.outlet_id', $outletIds)
                ->whereNull('si.voided_at')
                ->whereNull('s.deleted_at')
                ->where('s.status', '=', 'PAID');
            $this->scopeService->applySalesScope($itemQuery, $scope, 's');

            $itemRows = $itemQuery
                ->selectRaw("{$businessDateExpr} as business_date")
                ->selectRaw('COALESCE(SUM(si.qty), 0) as item_sold')
                ->groupBy('business_date')
                ->get();
            foreach ($itemRows as $itemRow) {
                $result->addItemAggregate($itemRow);
            }
        }

        return $result->result($from->toDateString(), $to->toDateString());
    }

    /** @return array<string, array<int, string>> */
    private function authorizedOutletTimezones(array $scope): array
    {
        $allowed = array_fill_keys(array_map('strval', (array) ($scope['allowed_outlet_ids'] ?? [])), true);
        $selected = (string) ($scope['selected_outlet_id'] ?? '');
        $grouped = [];
        foreach ((array) ($scope['allowed_outlets'] ?? []) as $outlet) {
            $id = (string) ($outlet['id'] ?? '');
            if ($id === '' || !isset($allowed[$id]) || ($selected !== '' && $selected !== $id)) {
                continue;
            }
            $timezone = TransactionDate::normalizeTimezone((string) ($outlet['timezone'] ?? ''), TransactionDate::appTimezone());
            $grouped[$timezone][] = $id;
        }
        return $grouped;
    }

    private function paymentBucketExpression(string $type, string $name): string
    {
        $haystack = "LOWER(CONCAT_WS(' ', COALESCE(s.channel, ''), COALESCE(s.online_order_source, ''), COALESCE({$type}, ''), COALESCE({$name}, '')))";

        // Identical precedence/buckets to ReportPortalAnalyticsService.
        return implode(' ', [
            'CASE',
            "WHEN {$type} = 'CASH' THEN 'tunai'",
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
}
