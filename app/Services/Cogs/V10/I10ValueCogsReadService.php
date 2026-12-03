<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use App\Services\StockInventory\ActualStockLedgerViewService;
use App\Support\SaleStatuses;
use App\Support\TransactionDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/** ERP V10 I10: read-only Value COGS for ONE submitted-opname anchor.
 * Physical Actual Stock is NOT reduced again for recipe consumption.
 * All OS/WH receipts are sourced from the same canonical authoritative timeline as I08.
 */
final class I10ValueCogsReadService
{
    private const MAX_EVENTS = 100000;

    public function __construct(
        private readonly I08VarianceReadService $variance,
        private readonly I09AllocationReadService $allocation,
        private readonly ActualStockLedgerViewService $actualLedger,
    ) {}

    public function assertReady(): void
    {
        $this->variance->assertReady();
        foreach (['stk_par_stocks', 'stk_skus', 'stk_categories', 'stk_goods_receipts',
            'stk_stock_opnames', 'sales', 'access_portals', 'access_menus'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException('I10 prerequisite missing: '.$table);
        }
    }

    public function outlets(?string $lockedId): array { return $this->variance->outlets($lockedId); }
    public function opnames(string $outletId, string $from, string $to): array { return $this->variance->opnames($outletId, $from, $to); }

    /** @return array<string,mixed> */
    public function preview(string $outletId, string $opnameId, int $page = 1, int $perPage = 50, string $search = ''): array
    {
        $this->assertReady();
        $v = $this->variance->preview($outletId, $opnameId);
        [$closing, $opening] = $this->variance->anchored($outletId, $opnameId);
        $endDate = $closing->opname_date->toDateString();
        $startDate = $opening?->opname_date?->toDateString();
        $endAt = CarbonImmutable::parse((string) $closing->submitted_at, config('app.timezone', 'UTC'));
        $startAt = $opening ? CarbonImmutable::parse((string) $opening->submitted_at, config('app.timezone', 'UTC')) : null;
        $blockers = $v['warnings'];

        $par = DB::table('stk_par_stocks as p')
            ->join('stk_skus as s', 's.id', '=', 'p.sku_id')
            ->leftJoin('stk_categories as c', 'c.id', '=', 's.category_id')
            ->leftJoin('stk_uoms as u', 'u.id', '=', 's.base_uom_id')
            ->where('p.outlet_id', $outletId)->where('p.is_active', true)
            ->orderBy('s.sku_code')->get([
                'p.sku_id', 'p.par_qty', 's.sku_code', 's.name as sku_name',
                'c.name as category_name', 'u.code as base_uom_code', 'u.symbol as base_uom_symbol',
            ]);
        $parBySku = $par->keyBy(fn ($p) => (string) $p->sku_id);
        if ($par->count() !== $parBySku->count()) $blockers[] = 'DUPLICATE_ACTIVE_PAR_STOCK';

        // One authoritative scan, not separate warehouse/shopping queries that could double-count partial GR.
        $timeline = $this->actualLedger->authoritativeTimeline($outletId);
        if ($timeline->count() > self::MAX_EVENTS) {
            throw new RuntimeException('I10 timeline exceeds safety limit; add a materialized read-model before using this outlet.');
        }
        $current = []; $receipts = []; $receiptRefs = []; $unresolved = [];
        foreach ($timeline as $e) {
            $sku = (string) ($e['sku_id'] ?? '');
            if ($sku === '') continue;
            // Running balance is the authoritative physical current state, not stk_inventory_balances cache.
            $current[$sku] = I08VarianceMath::normalize(self::decimalSource($e['balance_after'] ?? 0));
            if (($e['kind'] ?? null) !== 'goods_receipt') continue;
            $day = (string) ($e['business_date'] ?? '');
            if ($day > $endDate || ($startDate && $day < $startDate)) continue;
            $at = self::eventAt($e['event_at'] ?? null, $day);
            if (($startAt && ! $at->greaterThan($startAt)) || $at->greaterThan($endAt)) continue;
            $referenceType = (string) ($e['reference_type'] ?? '');
            $referenceId = (string) ($e['reference_id'] ?? '');
            $lineId = (string) ($e['reference_line_id'] ?? '');
            $quantity = I08VarianceMath::normalize(self::decimalSource($e['quantity'] ?? 0));
            $id = $referenceType.'|'.$referenceId.'|'.$lineId.'|'.$at->format('Y-m-d H:i:s');
            if (isset($receiptRefs[$id])) { $blockers[] = 'DUPLICATE_CANONICAL_RECEIPT_EVENT'; continue; }
            $receiptRefs[$id] = [$sku, $referenceType, $referenceId, $quantity, $at->format('Y-m-d H:i:s')];
            if ($referenceType === 'wh_v3_goods_receipt') $bucket = 'wh';
            elseif ($referenceType === 'stk_goods_receipt') { $bucket = 'pending'; $unresolved[$referenceId] = true; }
            else { $bucket = 'unknown'; $blockers[] = 'UNKNOWN_RECEIPT_SOURCE:'.$referenceType; }
            $receipts[$sku][] = ['reference_id' => $referenceId, 'bucket' => $bucket, 'quantity' => $quantity];
        }
        $receiptTypes = [];
        foreach (array_chunk(array_keys($unresolved), 500) as $ids) {
            foreach (DB::table('stk_goods_receipts')->whereIn('id', $ids)->get(['id', 'receipt_type']) as $r) {
                $receiptTypes[(string) $r->id] = (string) $r->receipt_type;
            }
        }
        $totals = [
            'os_value' => [], 'wh_value' => [], 'sold_valuation_value' => [],
            'gross_shortage_value' => [], 'spoil_value' => [], 'residual_variance_value' => [],
            'surplus_value' => [], 'closing_opname_value' => [], 'opening_value' => [],
        ];
        $rows = []; $inOpname = [];
        foreach ($v['items'] as $s) $inOpname[(string) $s['sku_id']] = $s;
        $allSkuIds = array_unique(array_merge(array_keys($inOpname), $parBySku->keys()->all()));
        foreach ($allSkuIds as $skuId) {
            $base = $inOpname[$skuId] ?? null;
            $p = $parBySku->get($skuId);
            $warnings = $base['warnings'] ?? [];
            if (! $p) $warnings[] = 'SKU_NOT_IN_ACTIVE_PAR_STOCK';
            if (! $base) $warnings[] = 'SKU_MISSING_FROM_SUBMITTED_OPNAME';
            $os = '0.00000000'; $wh = '0.00000000';
            foreach ($receipts[$skuId] ?? [] as $e) {
                $kind = $e['bucket'];
                if ($kind === 'pending') {
                    $kind = $receiptTypes[$e['reference_id']] ?? 'unknown';
                    $kind = $kind === 'warehouse' ? 'wh' : ($kind === 'outlet_shopping' ? 'os' : 'unknown');
                }
                if ($kind === 'unknown') { $warnings[] = 'UNCLASSIFIED_RECEIPT_SOURCE'; continue; }
                if ($kind === 'os') $os = I08VarianceMath::add($os, $e['quantity']);
                if ($kind === 'wh') $wh = I08VarianceMath::add($wh, $e['quantity']);
            }
            if ($base && ! I10ValueCogsMath::receiptSplit($base['receipt_qty'], $os, $wh)) {
                $warnings[] = 'RECEIPT_SPLIT_NOT_RECONCILED';
            }
            $cost = (string) ($base['unit_cost'] ?? '0.00000000');
            $movement = $base ? [
                'opening_qty' => $base['opening_qty'], 'net_sold_consumption_qty' => $base['net_sold_consumption_qty'],
                'other_movement_qty' => $base['other_movement_qty'], 'spoil_qty' => $base['spoil_qty'],
                'gross_shortage_qty' => $base['gross_shortage_qty'], 'residual_shortage_qty' => $base['residual_shortage_qty'],
                'surplus_qty' => $base['surplus_qty'], 'closing_opname_qty' => $base['actual_qty'],
            ] : null;
            $check = $base ? I10ValueCogsMath::reconcile($base['opening_qty'], $os, $wh,
                $base['net_sold_consumption_qty'], $base['other_movement_qty'], $base['spoil_qty'],
                $base['residual_shortage_qty'], $base['surplus_qty'], $base['actual_qty']) : null;
            if ($check && $check['delta_to_opname'] !== I08VarianceMath::ZERO) $warnings[] = 'WATERFALL_NOT_RECONCILED';
            if ($base && $base['net_sold_consumption_qty'] !== I08VarianceMath::ZERO
                && ! str_starts_with($base['net_sold_consumption_qty'], '-')) {
                $warnings[] = 'POSITIVE_NET_CONSUMPTION_REVIEW_REVERSALS';
            }
            $needsCost = $base && collect([$base['opening_qty'], $base['receipt_qty'], $base['net_sold_consumption_qty'],
                $base['spoil_qty'], $base['actual_qty'], $base['gross_shortage_qty'], $base['surplus_qty']])
                ->contains(fn ($q) => I08VarianceMath::normalize((string) $q) !== I08VarianceMath::ZERO);
            if ($needsCost && ! ExactDecimal::greaterThanZero($cost)) $warnings[] = 'COST_MISSING_FOR_STOCK_VALUATION';
            $costUsable = $base !== null && (! $needsCost || ExactDecimal::greaterThanZero($cost));
            $receiptVerified = ! in_array('UNCLASSIFIED_RECEIPT_SOURCE', $warnings, true)
                && ! in_array('RECEIPT_SPLIT_NOT_RECONCILED', $warnings, true);
            $values = [];
            foreach (['os_value' => $os, 'wh_value' => $wh,
                'sold_valuation_value' => $base['net_sold_consumption_qty'] ?? '0',
                'gross_shortage_value' => $base['gross_shortage_qty'] ?? '0',
                'spoil_value' => $base['spoil_qty'] ?? '0',
                'residual_variance_value' => $base['residual_shortage_qty'] ?? '0',
                'surplus_value' => $base['surplus_qty'] ?? '0',
                'closing_opname_value' => $base['actual_qty'] ?? '0',
                'opening_value' => $base['opening_qty'] ?? '0'] as $key => $qty) {
                $values[$key] = ($costUsable && ($receiptVerified || ! in_array($key, ['os_value', 'wh_value'], true)))
                    ? I10ValueCogsMath::value((string) $qty, $cost) : null;
                $totals[$key][] = $values[$key];
            }
            $warnings = array_values(array_unique($warnings)); sort($warnings, SORT_STRING);
            foreach ($warnings as $w) $blockers[] = $w.':'.$skuId;
            $rows[] = [
                'sku_id' => (string) $skuId,
                'sku_code' => (string) ($base['sku_code'] ?? $p?->sku_code ?? ''),
                'sku_name' => (string) ($base['sku_name'] ?? $p?->sku_name ?? ''),
                'base_uom' => (string) ($base['base_uom'] ?? $p?->base_uom_symbol ?? $p?->base_uom_code ?? ''),
                'category' => (string) ($p?->category_name ?? 'Tidak diklasifikasi'),
                'par_stock_qty' => $p ? I08VarianceMath::normalize((string) $p->par_qty) : null,
                'actual_now_qty' => $current[$skuId] ?? null,
                'in_active_par' => (bool) $p, 'in_closing_opname' => (bool) $base,
                'os_qty' => $os, 'wh_qty' => $wh,
                'unit_cost' => $base ? $cost : null,
                'cost_source' => $base['cost_source'] ?? null,
                ...($movement ?? array_fill_keys(['opening_qty','net_sold_consumption_qty','other_movement_qty',
                    'spoil_qty','gross_shortage_qty','residual_shortage_qty','surplus_qty','closing_opname_qty'], null)),
                'reconciliation_delta_qty' => $check['delta_to_opname'] ?? null,
                ...$values, 'warnings' => $warnings,
            ];
        }
        // Receipts on SKUs absent from BOTH Par Stock and closing Opname must never vanish from totals.
        foreach (array_keys($receipts) as $sku) {
            if (! in_array($sku, $allSkuIds, true)) {
                $blockers[] = 'RECEIPT_SKU_NOT_IN_PAR_OR_OPNAME:'.$sku;
                $totals['os_value'][] = null;
                $totals['wh_value'][] = null;
            }
        }
        usort($rows, static fn ($a, $b) => strcmp($a['sku_code'].'|'.$a['sku_id'], $b['sku_code'].'|'.$b['sku_id']));
        $summary = [];
        foreach ($totals as $key => $values) $summary[$key] = I10ValueCogsMath::sumMoney($values);
        // One source for the original HPP (posted historical cost), do not substitute 0 on blocked allocations.
        $allocation = null;
        if ($v['ready_for_allocation'] && $startAt) {
            try { $allocation = $this->allocation->preview($outletId, $opnameId, 1, 1); }
            catch (Throwable) { $blockers[] = 'I09_HPP_SOURCE_UNAVAILABLE'; }
        }
        $summary['item_sold_ledger_value'] = ($allocation['ready_for_allocation'] ?? false)
            ? $allocation['summary']['original_hpp_value'] : null;
        $summary['adjusted_hpp_preview_value'] = ($allocation['ready_for_allocation'] ?? false)
            ? $allocation['summary']['adjusted_hpp_value'] : null;
        if ($allocation && ! $allocation['ready_for_allocation']) $blockers[] = 'I09_HPP_ALLOCATION_BLOCKED';
        $timezone = (string) (DB::table('outlets')->where('id', $outletId)->value('timezone') ?? '');
        $timezone = TransactionDate::normalizeTimezone($timezone, TransactionDate::appTimezone());
        $summary['omzet_date'] = $this->revenue($outletId, $endDate, $endDate, $timezone, null, $endAt);
        $summary['omzet_period'] = $startAt
            ? $this->revenue($outletId, $startDate, $endDate, $timezone, $startAt, $endAt) : null;
        $blockers = array_values(array_unique($blockers)); sort($blockers, SORT_STRING);
        $fingerprint = hash('sha256', json_encode([
            'engine' => 'erp-v10-i10-value-cogs-v1', 'outlet' => $outletId, 'opname' => $opnameId,
            'i08' => $v['source_fingerprint'], 'i09' => $allocation['allocation_fingerprint'] ?? null,
            'par' => $par->map(fn ($p) => [(string) $p->sku_id, (string) $p->par_qty])->all(),
            'receipts' => $receiptRefs, 'current' => $current, 'summary' => $summary, 'rows' => $rows,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $filtered = $search === '' ? $rows : array_values(array_filter($rows, static fn ($r) =>
            str_contains(mb_strtolower($r['sku_code'].' '.$r['sku_name'].' '.$r['category']), mb_strtolower($search))));
        return [
            'engine' => 'erp-v10-i10-value-cogs-v1', 'read_only' => true,
            'outlet_id' => $outletId, 'stock_opname_id' => $opnameId,
            'date' => $endDate, 'opening_date' => $startDate, 'closing_date' => $endDate,
            'opening_submitted_at' => $startAt?->toIso8601String(),
            'closing_submitted_at' => $endAt->toIso8601String(),
            'actual_now_semantics' => 'authoritative_physical_current_not_historical_opname',
            'monetary_semantics' => 'SKU values use closing-opname canonical unit cost; historical posted Item Sold HPP is separate',
            'source_fingerprint' => $fingerprint, 'variance_fingerprint' => $v['source_fingerprint'],
            'allocation_fingerprint' => $allocation['allocation_fingerprint'] ?? null,
            'ready_for_financial_use' => $blockers === [] && ($allocation['ready_for_allocation'] ?? false),
            'warnings' => $blockers, 'coverage' => $v['coverage'], 'summary' => $summary,
            'items' => array_slice($filtered, ($page - 1) * $perPage, $perPage),
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => count($filtered),
                'last_page' => max(1, (int) ceil(count($filtered) / $perPage))],
            'inventory_total_rows' => count($rows), 'active_par_rows' => $parBySku->count(),
            'notes' => ['No manual procurement mirrors or double physical decrement from recipe sales.',
                'Receipt classification uses the authoritative I08 GR source. No pending/draft receipts.',
                'If any SKU lacks a valid cost, monetary totals are NULL (not zero).',
                'Comparison of period opening/closing applies ONLY between submitted stock opnames.'],
        ];
    }

    private function revenue(string $outlet, string $from, string $to, string $timezone,
        ?CarbonImmutable $after, CarbonImmutable $until): string
    {
        $query = DB::table('sales as s')->where('s.outlet_id', $outlet)
            ->where('s.status', SaleStatuses::PAID)->whereNull('s.deleted_at')
            ->where('s.created_at', '<=', $until->format('Y-m-d H:i:s'));
        if ($after) $query->where('s.created_at', '>', $after->format('Y-m-d H:i:s'));
        TransactionDate::applyExactBusinessDateScope($query, 's.created_at', $from, $to, $timezone, 's.sale_number');
        $total = (string) $query->sum('s.grand_total');
        return ExactDecimal::normalize($total === '' ? '0' : $total, 2);
    }

    private static function eventAt(mixed $value, string $businessDate): CarbonImmutable
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '' || strlen($raw) === 10) {
            $day = $raw === '' ? $businessDate : $raw;
            return CarbonImmutable::parse($day.' 00:00:00', 'Asia/Jakarta')->setTimezone(config('app.timezone', 'UTC'));
        }
        return CarbonImmutable::parse($raw, config('app.timezone', 'UTC'));
    }

    private static function decimalSource(mixed $value): string
    {
        return number_format((float) $value, 8, '.', '');
    }
}
