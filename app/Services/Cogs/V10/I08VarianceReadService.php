<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use App\Models\StockInventory\StockOpname;
use App\Support\SaleStatuses;
use App\Support\TransactionDate;
use App\Services\Cogs\CanonicalStockVarianceLedgerService;
use App\Services\Cogs\CogsValuationResolverService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * I08 is a READ-ONLY, anchored variance preview. It does not mutate balances,
 * consumption, stock-opname, legacy variance, or GL. I09 owns allocation.
 *
 * Spoil is a distinct evidence register and never writes a second inventory
 * movement. Actual physical ledger excludes theoretical sale consumption.
 */
final class I08VarianceReadService
{
    private const SPOIL = 'cogs_v10_i08_spoil_evidences';

    public function __construct(
        private readonly CanonicalStockVarianceLedgerService $canonical,
        private readonly CogsValuationResolverService $valuation,
    ) {}

    public function assertReady(): void
    {
        foreach (['stk_stock_opnames', 'stk_stock_opname_items', 'stk_skus',
            'cogs_sale_consumptions', 'cogs_sale_consumption_items',
            'cogs_v10_i06_outlet_rollouts', 'sales', 'sale_items', self::SPOIL] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException('I08 migration/prerequisite missing: '.$table);
        }
    }

    public function outlets(?string $lockedId): array
    {
        return DB::table('outlets')->where('is_active', true)
            ->whereRaw('LOWER(COALESCE(type, ?)) = ?', ['outlet', 'outlet'])
            ->when($lockedId !== null, fn ($q) => $q->where('id', $lockedId))
            ->orderBy('name')->get(['id', 'name'])
            ->map(static fn ($o) => ['id' => (string) $o->id, 'name' => (string) $o->name])->all();
    }

    public function opnames(string $outletId, string $dateFrom, string $dateTo): array
    {
        $query = StockOpname::query()->where('outlet_id', $outletId)
            ->where('status', 'submitted')->whereNotNull('submitted_at')
            ->whereBetween('opname_date', [$dateFrom, $dateTo]);
        // Resolve reset boundary once instead of performing one query per
        // listed opname (a prior source of N+1 delay).
        $reset = $this->canonical->resetBoundary($outletId);
        if ($reset) {
            $query->where('submitted_at', '>', $reset['executed_at'])
                ->where('opname_date', '>=', $reset['business_date']);
        }
        return $query->orderByDesc('opname_date')->orderByDesc('submitted_at')->limit(90)
            ->get(['id', 'outlet_id', 'opname_date', 'submitted_at', 'status'])
            ->map(fn ($opname) => [
                'id' => (string) $opname->id,
                'date' => $opname->opname_date->toDateString(),
                'submitted_at' => $opname->submitted_at?->toIso8601String(),
            ])->values()->all();
    }

    public function anchored(string $outletId, string $opnameId): array
    {
        $opname = StockOpname::query()->with(['items.sku.baseUom'])
            ->where('outlet_id', $outletId)->findOrFail($opnameId);
        if ($opname->status !== 'submitted' || ! $this->canonical->isCanonicalSubmittedOpname($opname)) {
            throw ValidationException::withMessages(['stock_opname_id' => ['Opname submitted tidak canonical atau sudah melewati reset stok.']]);
        }
        if ($opname->items->isEmpty()) {
            throw ValidationException::withMessages(['stock_opname_id' => ['Opname tidak memiliki bahan.']]);
        }
        return [$opname, $this->canonical->previousSubmittedOpname($opname)];
    }

    /**
     * @return array<string,mixed>
     */
    public function preview(string $outletId, string $opnameId): array
    {
        $this->assertReady();
        [$opname, $previous] = $this->anchored($outletId, $opnameId);
        $day = $opname->opname_date->toDateString();
        $from = $previous?->opname_date?->toDateString();
        $counted = $opname->items->pluck('sku_id')->map(fn ($s) => (string) $s)->all();
        if (count($counted) !== count(array_unique($counted))) {
            throw ValidationException::withMessages(['stock_opname_id' => ['SKU duplikat pada opname; perbaiki sebelum perhitungan.']]);
        }
        $opening = $previous?->items?->keyBy(fn ($i) => (string) $i->sku_id) ?? collect();
        $movements = $this->canonical->movementSet($opname, $previous, $counted);
        $spoil = DB::table(self::SPOIL)->where('stock_opname_id', $opnameId)
            ->where('outlet_id', $outletId)->orderBy('id')->get();
        $spoilGrouped = $spoil->where('status', 'active')->groupBy('sku_id');
        $uncovered = array_values(array_diff($movements['all_movement_sku_ids'] ?? [], $counted));
        // I07 coverage: a PAID, non-voided sale lacking posted consumption
        // MUST NOT be interpreted as SKU consumption zero.
        $timezone = (string) (DB::table('outlets')->where('id', $outletId)->value('timezone') ?? '');
        $timezone = TransactionDate::normalizeTimezone($timezone, TransactionDate::appTimezone());
        $unprocessedQuery = DB::table('sale_items as si')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->where('s.outlet_id', $outletId)->where('si.outlet_id', $outletId)
            ->where('s.status', SaleStatuses::PAID)->whereNull('s.deleted_at')
            ->whereNull('si.voided_at')->where('si.qty', '>', 0)
            ->where('s.created_at', '<=', $opname->submitted_at)
            ->when($previous !== null, fn ($q) => $q->where('s.created_at', '>', $previous->submitted_at))
            ->whereNotExists(static function ($q): void {
                $q->selectRaw('1')->from('cogs_sale_consumptions as c')
                    ->whereColumn('c.sale_item_id', 'si.id')
                    ->where('c.movement_type', 'sale_consumption')
                    ->where('c.status', 'posted');
            });
        TransactionDate::applyExactBusinessDateScope($unprocessedQuery, 's.created_at',
            $from ?? $day, $day, $timezone, 's.sale_number');
        $unprocessedSales = $unprocessedQuery->exists();
        $exceptions = DB::table('cogs_sale_consumptions')
            ->where('outlet_id', $outletId)->where('movement_type', 'exception')
            ->where('status', 'open')->where('business_date', '<=', $day)
            ->when($from !== null, fn ($q) => $q->where('business_date', '>=', $from))
            ->count();
        // Another producer may already record physical spoil in the valuation-only
        // movement table; do not silently consume the same evidence twice.
        $otherSpoilMovements = Schema::hasTable('stk_inventory_movements')
            ? DB::table('stk_inventory_movements')->where('outlet_id', $outletId)
                ->whereIn('movement_type', ['spoil', 'stock_spoil', 'spoilage', 'wastage'])
                ->where('business_date', '<=', $day)
                ->when($from !== null, fn ($q) => $q->where('business_date', '>=', $from))
                ->count() : 0;

        $rows = []; $globalBlockers = [];
        if (! $previous) $globalBlockers[] = 'OPENING_OPNAME_MISSING';
        if ($exceptions > 0) $globalBlockers[] = 'OPEN_SALE_CONSUMPTION_EXCEPTION';
        if ($unprocessedSales) $globalBlockers[] = 'UNPOSTED_PAID_SALE_ITEMS';
        if ($uncovered) $globalBlockers[] = 'UNCOUNTED_MOVEMENT_SKU';
        if ($otherSpoilMovements > 0) $globalBlockers[] = 'OTHER_SPOIL_MOVEMENT_SOURCE_REQUIRES_RECONCILIATION';
        if (! empty($movements['context']['reset_boundary']) && ! $previous) $globalBlockers[] = 'OPENING_AFTER_RESET_UNVERIFIED';
        $globalBlockers = array_values(array_unique($globalBlockers));
        $sum = ['gross_shortage_value' => '0.00', 'spoil_value' => '0.00',
            'residual_variance_value' => '0.00', 'surplus_value' => '0.00'];
        foreach ($opname->items as $item) {
            $sku = $item->sku;
            $id = (string) $item->sku_id;
            $warn = [];
            if (! $sku || ! $sku->baseUom) { $warn[] = 'SKU_OR_BASE_UOM_MISSING'; }
            $start = $opening->get($id);
            if ($previous && ! $start) $warn[] = 'OPENING_SKU_MISSING';
            $begin = $start ? (string) $start->actual_qty : I08VarianceMath::ZERO;
            $m = $movements['by_sku']->get($id);
            $receipts = self::sourceQty($m?->goods_receipt_qty ?? 0);
            $sales = self::sourceQty($m?->sale_consumption_qty ?? 0);
            $other = self::sourceQty($m?->other_movement_qty ?? 0);
            if (I08VarianceMath::normalize($other) !== I08VarianceMath::ZERO) $warn[] = 'UNCLASSIFIED_OTHER_MOVEMENT';
            $expectedMovement = I08VarianceMath::add($receipts, I08VarianceMath::add($sales, $other));
            if ($m && I08VarianceMath::normalize($expectedMovement) !== self::sourceQty($m->movement_qty)) {
                $warn[] = 'CANONICAL_MOVEMENT_RECONCILIATION_FAILED';
            }
            $spoilQty = I08VarianceMath::ZERO;
            foreach ($spoilGrouped->get($id, collect()) as $evidence) {
                $spoilQty = I08VarianceMath::add($spoilQty, (string) $evidence->quantity_base);
            }
            $quantities = I08VarianceMath::reconcile($begin, $receipts, $sales, $other,
                (string) $item->actual_qty, $spoilQty);
            if ($quantities['balance_check'] !== I08VarianceMath::ZERO) $warn[] = 'BALANCE_NOT_RECONCILED';
            if (str_starts_with($quantities['expected_pre_spoil'], '-')) $warn[] = 'NEGATIVE_EXPECTED_PRE_SPOIL';
            if (str_starts_with($quantities['expected_post_spoil'], '-')) $warn[] = 'NEGATIVE_EXPECTED_POST_SPOIL';
            if (ExactDecimal::compare($spoilQty, $quantities['gross_shortage_qty']) > 0) {
                $warn[] = 'SPOIL_EXCEEDS_GROSS_SHORTAGE';
            }
            $cost = $this->valuation->resolve($outletId, $id, $day, 0.0);
            $unitCost = ExactDecimal::normalize(number_format(max(0.0, (float) ($cost['unit_cost'] ?? 0)), 4, '.', ''), 8);
            if ($unitCost === I08VarianceMath::ZERO && ($quantities['gross_shortage_qty'] !== I08VarianceMath::ZERO
                || $spoilQty !== I08VarianceMath::ZERO || $quantities['surplus_qty'] !== I08VarianceMath::ZERO)) {
                $warn[] = 'MISSING_UNIT_COST';
            }
            if (str_contains((string) ($cost['source'] ?? ''), 'fallback')) {
                $warn[] = 'NONHISTORICAL_COST_FALLBACK';
            }
            $values = [
                'gross_shortage_value' => I08VarianceMath::value($quantities['gross_shortage_qty'], $unitCost),
                'spoil_value' => I08VarianceMath::value($spoilQty, $unitCost),
                'residual_variance_value' => I08VarianceMath::value($quantities['residual_shortage_qty'], $unitCost),
                'surplus_value' => I08VarianceMath::value($quantities['surplus_qty'], $unitCost),
            ];
            foreach ($values as $key => $value) $sum[$key] = ExactDecimal::add($sum[$key], $value, 2);
            $rows[] = [
                'sku_id' => $id, 'sku_code' => (string) ($sku->sku_code ?? ''),
                'sku_name' => (string) ($sku->name ?? ''),
                'base_uom' => (string) ($sku?->baseUom?->symbol ?? $sku?->baseUom?->code ?? ''),
                'opening_qty' => I08VarianceMath::normalize($begin),
                'receipt_qty' => $receipts, 'net_sold_consumption_qty' => $sales,
                'other_movement_qty' => $other, ...$quantities,
                'unit_cost' => $unitCost, 'cost_source' => (string) ($cost['source'] ?? 'unavailable'),
                'cost_source_id' => $cost['source_id'] ?? null,
                ...$values, 'warnings' => $warn,
                'spoil_evidence_ids' => $spoilGrouped->get($id, collect())->pluck('id')->map(fn ($v) => (string) $v)->all(),
                'movement_count' => (int) ($m?->movement_count ?? 0),
            ];
        }
        usort($rows, static fn ($a, $b) => strcmp($a['sku_code'].'|'.$a['sku_id'], $b['sku_code'].'|'.$b['sku_id']));
        $allWarnings = array_values(array_unique(array_merge($globalBlockers, ...array_map(static fn ($r) => $r['warnings'], $rows))));
        sort($allWarnings, SORT_STRING);
        $evidenceRows = $spoil->map(static fn ($r) => [
            (string) $r->id, (string) $r->sku_id, (string) $r->quantity_base,
            (string) $r->status, (string) $r->source_key, (string) $r->business_date,
        ])->all();
        $fingerprint = hash('sha256', json_encode([
            'engine' => 'erp-v10-i08-canonical-v1',
            'opname_id' => $opnameId, 'opname_submitted_at' => (string) $opname->submitted_at,
            'previous_opname_id' => $previous?->id, 'previous_submitted_at' => (string) $previous?->submitted_at,
            'movement_fingerprint' => $movements['fingerprint'],
            'spoil_evidence' => $evidenceRows,
            'rows' => $rows, 'exceptions' => $exceptions, 'uncovered' => $uncovered,
            'other_spoil_movements' => $otherSpoilMovements, 'unprocessed_sales' => $unprocessedSales,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return [
            'engine' => 'erp-v10-i08-canonical-v1', 'read_only' => true,
            'outlet_id' => $outletId, 'stock_opname_id' => $opnameId,
            'closing_date' => $day, 'opening_opname_id' => $previous?->id,
            'opening_date' => $from, 'source_fingerprint' => $fingerprint,
            'movement_source_fingerprint' => $movements['fingerprint'],
            'ready_for_allocation' => $allWarnings === [], 'warnings' => $allWarnings,
            'coverage' => ['open_consumption_exceptions' => $exceptions,
                'unprocessed_paid_sale_items_exist' => $unprocessedSales,
                'uncounted_movement_sku_ids' => $uncovered,
                'other_spoil_movement_count' => $otherSpoilMovements,
                'requires_submitted_opname' => true],
            'totals' => $sum, 'items' => $rows,
            'spoil_evidences' => $spoil->map(static fn ($r) => [
                'id' => (string) $r->id, 'sku_id' => (string) $r->sku_id,
                'quantity_base' => (string) $r->quantity_base, 'source_key' => (string) $r->source_key,
                'business_date' => (string) $r->business_date, 'status' => (string) $r->status,
                'created_at' => (string) $r->created_at,
            ])->values()->all(),
        ];
    }

    private static function sourceQty(float|int|string $quantity): string
    {
        // The pre-existing canonical service aggregates with floats; turn them
        // into an explicit 8-place signed decimal before I08 string calculations.
        return I08VarianceMath::normalize(number_format((float) $quantity, 8, '.', ''));
    }
}
