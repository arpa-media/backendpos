<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use App\Services\Cogs\CanonicalStockVarianceLedgerService;
use App\Services\StockInventory\ActualStockLedgerViewService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Quantity-only read model from I10 canonical daily snapshots, with provenance from
 * the SAME physical GR + COGS consumption source as I08 (no new inventory ledger).
 * Between two submitted opnames a movement is attributed to a date only when the
 * opening is the immediately preceding calendar day. Gaps fail closed.
 */
final class I12HppMovementReadService
{
    private const MAX_DAYS = 62;
    private const CHUNK_DAYS = 7;
    private const MAX_SKUS = 2000;
    private const MAX_SOURCES = 800;

    public function __construct(
        private readonly I10ValueCogsReadService $i10,
        private readonly I08VarianceReadService $i08,
        private readonly CanonicalStockVarianceLedgerService $canonical,
        private readonly ActualStockLedgerViewService $actual,
    ) {}

    public function assertReady(): void
    {
        $this->i10->assertReady();
        foreach (['stk_par_stocks', 'stk_stock_opnames', 'stk_stock_opname_items',
            'cogs_sale_consumptions', 'cogs_sale_consumption_items', 'access_portals',
            'access_menus', 'cogs_v10_i08_spoil_evidences'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException('I12 prerequisite missing: '.$table);
        }
    }

    public function outlets(?string $lockedId): array
    {
        return $this->i10->outlets($lockedId);
    }

    /** @return array<string,mixed> */
    public function preview(string $outletId, string $from, string $to, int $part): array
    {
        $this->assertReady();
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $to);
        if (! $start || ! $end || $start->toDateString() !== $from || $end->toDateString() !== $to ||
            $end->lessThan($start) || $end->diffInDays($start) + 1 > self::MAX_DAYS) {
            throw new \InvalidArgumentException('Rentang tanggal 1–62 hari harus valid.');
        }
        $totalDays = (int) $start->diffInDays($end) + 1;
        $parts = (int) ceil($totalDays / self::CHUNK_DAYS);
        if ($part < 1 || $part > $parts) throw new \InvalidArgumentException('Part out of range.');
        $fromPart = $start->addDays(($part - 1) * self::CHUNK_DAYS);
        $toPart = $fromPart->addDays(min(self::CHUNK_DAYS - 1, $totalDays - 1 - (($part - 1) * self::CHUNK_DAYS)));
        $opnames = $this->i08->opnames($outletId, $start->subDay()->toDateString(), $to);
        // I08 listing limits to 90. Never claim completeness if that limit is reached.
        if (count($opnames) >= 90) throw new RuntimeException('I08 opname list capped at 90.');
        $byDate = [];
        foreach ($opnames as $row) $byDate[(string) $row['date']][] = $row;
        $anchors = [];
        foreach ($opnames as $o) $anchors[] = [$o['date'], $o['id'], $o['submitted_at']];
        sort($anchors, SORT_REGULAR);
        $parRows = DB::table('stk_par_stocks')->where('outlet_id', $outletId)->where('is_active', true)
            ->orderBy('sku_id')->get(['sku_id','par_qty']);
        $parIds = $parRows->pluck('sku_id')->map(static fn ($id) => (string) $id)->all();
        if (count($parIds) !== count(array_unique($parIds))) throw new RuntimeException('Duplicate active Par Stock SKU.');
        $anchorFingerprint = hash('sha256', json_encode(['outlet' => $outletId, 'from' => $from,
            'to' => $to, 'anchors' => $anchors, 'par' => $parRows], JSON_THROW_ON_ERROR));

        $days = []; $bySku = []; $missingDays = []; $globalWarnings = [];
        for ($d = $fromPart; $d->lessThanOrEqualTo($toPart); $d = $d->addDay()) {
            $date = $d->toDateString(); $prior = $d->subDay()->toDateString();
            $current = $byDate[$date] ?? []; $prev = $byDate[$prior] ?? [];
            $day = ['date' => $date, 'status' => 'missing_opname', 'stock_opname_id' => $current[0]['id'] ?? null,
                'previous_opname_id' => $prev[0]['id'] ?? null, 'source_fingerprint' => null,
                'sku_count' => null, 'warnings' => []];
            if (count($current) !== 1 || count($prev) !== 1) {
                $day['warnings'][] = count($current) !== 1 ? 'CLOSING_OPNAME_MISSING_OR_DUPLICATE'
                    : 'PREVIOUS_DAY_OPNAME_MISSING_OR_DUPLICATE';
                $days[] = $day; $missingDays[] = $date; continue;
            }
            try {
                $source = $this->i10->preview($outletId, (string) $current[0]['id'], 1, self::MAX_SKUS + 1);
                $sourceRows = $source['items'] ?? [];
                if (($source['opening_date'] ?? null) !== $prior ||
                    (int) ($source['inventory_total_rows'] ?? -1) !== count($sourceRows) ||
                    count($sourceRows) > self::MAX_SKUS) {
                    throw new RuntimeException('I10 opening anchor or SKU cap mismatch.');
                }
                $day['status'] = 'read'; $day['source_fingerprint'] = $source['source_fingerprint'];
                $day['sku_count'] = count($sourceRows);
                // I09 allocation is not a prerequisite for movement quantities; warn separately.
                $day['financial_warnings'] = array_values(array_filter($source['warnings'] ?? [],
                    static fn ($w) => str_starts_with((string) $w, 'I09_')));
                $day['warnings'] = array_values(array_filter($source['warnings'] ?? [],
                    static fn ($w) => ! str_starts_with((string) $w, 'I09_')));
                foreach ($sourceRows as $sku) {
                    $id = (string) ($sku['sku_id'] ?? '');
                    if ($id === '' || isset($bySku[$id][$date])) {
                        $day['warnings'][] = 'DUPLICATE_OR_EMPTY_SKU'; continue;
                    }
                    if (! ($sku['in_active_par'] ?? false)) $day['warnings'][] = 'NON_PAR_SKU_INCLUDED:'.$id;
                    $bySku[$id][$date] = [
                        'date' => $date, 'sku_id' => $id,
                        'stock_opname_id' => (string) $current[0]['id'],
                        'source_fingerprint' => (string) $source['source_fingerprint'],
                        'opening_qty' => $sku['opening_qty'] ?? null,
                        'closing_opname_qty' => $sku['closing_opname_qty'] ?? null,
                        ...array_intersect_key($sku, array_flip(I12HppMovementMath::FLOW)),
                        'warnings' => $sku['warnings'] ?? [],
                    ];
                    $names[$id] = [
                        'sku_id' => $id, 'sku_code' => (string) ($sku['sku_code'] ?? ''),
                        'sku_name' => (string) ($sku['sku_name'] ?? ''),
                        'base_uom' => (string) ($sku['base_uom'] ?? ''),
                        'par_stock_qty' => $sku['par_stock_qty'] ?? null,
                        'in_active_par' => (bool) ($sku['in_active_par'] ?? false),
                        'actual_now_qty' => $sku['actual_now_qty'] ?? null,
                    ];
                }
                if ($day['warnings']) $day['status'] = 'partial';
            } catch (\Throwable $error) {
                $day['status'] = 'unverified';
                $day['warnings'] = ['I10_CANONICAL_DAILY_PREVIEW_UNAVAILABLE'];
                $missingDays[] = $date;
            }
            $days[] = $day;
        }
        $expected = count($days); $items = [];
        foreach ($bySku as $skuId => $perDate) {
            ksort($perDate);
            $value = I12HppMovementMath::aggregate((string) $skuId, array_values($perDate));
            if (count($perDate) !== $expected) {
                $value['warnings'][] = 'SKU_NOT_PRESENT_EVERY_DAY';
                $value['quantity_reconciled'] = false;
            }
            $items[] = [...($names[$skuId] ?? []), ...$value];
        }
        usort($items, static fn ($a, $b) => strcmp(($a['sku_code'] ?? '').'|'.$a['sku_id'], ($b['sku_code'] ?? '').'|'.$b['sku_id']));
        foreach ($days as $day) foreach ($day['warnings'] as $warning) $globalWarnings[] = $day['date'].':'.$warning;
        foreach ($items as $item) foreach ($item['warnings'] as $warning) $globalWarnings[] = $item['sku_id'].':'.$warning;
        $globalWarnings = array_values(array_unique($globalWarnings)); sort($globalWarnings, SORT_STRING);
        $complete = $missingDays === [] && $globalWarnings === [] && count($items) > 0 &&
            collect($items)->every(static fn ($row) => $row['quantity_reconciled'] === true);
        $fingerprint = hash('sha256', json_encode(['engine' => 'erp-v10-i12-movement-v1',
            'anchor' => $anchorFingerprint, 'part' => $part, 'days' => $days, 'items' => $items],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['engine' => 'erp-v10-i12-movement-v1', 'read_only' => true, 'outlet_id' => $outletId,
            'from' => $from, 'to' => $to, 'part' => $part, 'total_parts' => $parts,
            'part_from' => $fromPart->toDateString(), 'part_to' => $toPart->toDateString(),
            'range_anchor_fingerprint' => $anchorFingerprint, 'source_fingerprint' => $fingerprint,
            'quantity_reconciled' => $complete, 'coverage' => ['days_expected' => $expected,
                'days_with_sources' => $expected - count($missingDays), 'missing_days' => $missingDays,
                'sku_rows' => count($items), 'warnings_count' => count($globalWarnings)],
            'warnings' => $globalWarnings, 'days' => $days, 'items' => $items,
            'notes' => ['Only consecutive daily submitted-opname pairs qualify as dated movements.',
                'Opening and closing are balances, never summed over dates.',
                'Quantities use I10/I08 canonical consumption; not physical POS stock decrement.',
                'Details require matching daily I10 fingerprint and read the same provenance.',
                'Quantity-only preview; unit costs and accounting posting belong to I13–I15.',
                'Chunks are not an atomic DB snapshot. Reload when source changes.']];
    }

    /** Per-SKU, per-day source references, fetched on demand; no write side effects. */
    public function sources(string $outletId, string $opnameId, string $skuId, string $expectedFp): array
    {
        $this->assertReady();
        $preview = $this->i10->preview($outletId, $opnameId, 1, self::MAX_SKUS + 1);
        if (! hash_equals((string) $preview['source_fingerprint'], $expectedFp)) {
            throw new \DomainException('STALE_FINGERPRINT');
        }
        if ((int) $preview['inventory_total_rows'] > self::MAX_SKUS) {
            throw new RuntimeException('SKU safety limit exceeded.');
        }
        $sku = collect($preview['items'])->firstWhere('sku_id', $skuId);
        if (! $sku) throw new \DomainException('SKU_NOT_IN_OPNAME');
        [$closing, $opening] = $this->i08->anchored($outletId, $opnameId);
        if (! $opening || $opening->opname_date->toDateString() !== $closing->opname_date->subDay()->toDateString()) {
            throw new \DomainException('NON_DAILY_OPNAME_PAIR');
        }
        $movement = $this->canonical->movementSet($closing, $opening, [$skuId]);
        $trace = $movement['by_sku']->get($skuId)?->trace ?? null;
        $gr = $trace['goods_receipts'] ?? [];
        $consumptionIds = [];
        // Detail follows canonical statuses and time-window, never joins today's recipe.
        $source = DB::table('cogs_sale_consumption_items as ci')
            ->join('cogs_sale_consumptions as c', 'c.id', '=', 'ci.consumption_id')
            ->leftJoin('sales as s', 's.id', '=', 'c.sale_id')
            ->where('c.outlet_id', $outletId)->where('ci.sku_id', $skuId)
            ->whereBetween('c.business_date', [$opening->opname_date->toDateString(), $closing->opname_date->toDateString()])
            ->where(static function ($q): void {
                $q->where(static function ($x): void {
                    $x->where('c.movement_type', 'sale_consumption')->whereIn('c.status', ['posted','reversed']);
                })->orWhere(static function ($x): void {
                    $x->where('c.movement_type', 'sale_consumption_reversal')->where('c.status','posted');
                });
            })->orderBy('ci.id')->limit(self::MAX_SOURCES + 1)
            ->get(['ci.id as line_id', 'ci.movement_quantity', 'c.id as consumption_id',
                'c.sale_id', 'c.sale_item_id', 'c.movement_type','c.business_date',
                'c.processed_at', 'c.created_at as consumption_created_at', 's.created_at as sale_created_at']);
        if ($source->count() > self::MAX_SOURCES) throw new RuntimeException('Consumption source detail too large.');
        $openAt = CarbonImmutable::parse((string) $opening->submitted_at, config('app.timezone', 'UTC'));
        $closeAt = CarbonImmutable::parse((string) $closing->submitted_at, config('app.timezone', 'UTC'));
        foreach ($source as $r) {
            $event = $r->movement_type === 'sale_consumption_reversal'
                ? ($r->processed_at ?: $r->consumption_created_at)
                : ($r->sale_created_at ?: $r->processed_at ?: $r->consumption_created_at);
            $at = CarbonImmutable::parse((string) $event, config('app.timezone', 'UTC'));
            if (! $at->greaterThan($openAt) || $at->greaterThan($closeAt)) continue;
            $consumptionIds[] = ['reference_type' => (string) $r->movement_type,
                'reference_id' => (string) $r->consumption_id,
                'reference_line_id' => (string) $r->line_id,
                'sale_id' => (string) $r->sale_id, 'sale_item_id' => (string) $r->sale_item_id,
                'business_date' => substr((string) $r->business_date, 0, 10),
                'event_at' => $at->toIso8601String(),
                'signed_qty' => I08VarianceMath::normalize((string) $r->movement_quantity)];
        }
        $spoil = DB::table('cogs_v10_i08_spoil_evidences')
            ->where('outlet_id', $outletId)->where('stock_opname_id', $opnameId)
            ->where('sku_id', $skuId)->where('status', 'active')->orderBy('id')
            ->limit(self::MAX_SOURCES + 1)->get(['id', 'business_date', 'quantity_base', 'source_key']);
        if ($spoil->count() > self::MAX_SOURCES) throw new RuntimeException('Spoil sources too large.');
        return ['read_only' => true, 'outlet_id' => $outletId, 'sku_id' => $skuId,
            'stock_opname_id' => $opnameId, 'opening_opname_id' => (string) $opening->id,
            'source_fingerprint' => $preview['source_fingerprint'],
            'gr_documents' => array_values($gr), 'consumption_lines' => $consumptionIds,
            'spoil_evidences' => $spoil->map(static fn ($r) => ['reference_type' => 'i08_spoil_evidence',
                'reference_id' => (string) $r->id, 'quantity_base' => (string) $r->quantity_base,
                'business_date' => substr((string) $r->business_date, 0, 10),
                'source_key' => (string) $r->source_key])->all(),
            'variance_opname' => ['reference_type' => 'submitted_stock_opname',
                'reference_id' => $opnameId, 'residual_shortage_qty' => $sku['residual_shortage_qty'],
                'surplus_qty' => $sku['surplus_qty'], 'closing_qty' => $sku['closing_opname_qty']],
            'canonical_trace' => ['source_fingerprint' => $movement['fingerprint'],
                'consumption_event_count' => $trace['sale_consumption']['event_count'] ?? 0,
                'goods_receipt_line_count' => $trace['goods_receipt_line_count'] ?? 0],
            'notes' => ['GR references are canonical document-level rollups; amounts are not invoice costs.',
                'Reversals are shown separately; no current-recipe reconstruction or silent modifier guessing.']];
    }
}
