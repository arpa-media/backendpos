<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use RuntimeException;

/**
 * I13 valuation reads ONLY I12 movement and matching I10 canonical SKU costs.
 * Each GET is capped at seven calendar days and 2,000 SKUs. Never writes ledger or journals.
 * Different day-end unit costs create an explicit revaluation bridge, not false variance.
 */
final class I13HppValuationReadService
{
    private const MAX_SKUS = 2000;

    public function __construct(
        private readonly I12HppMovementReadService $movement,
        private readonly I10ValueCogsReadService $valueCogs,
    ) {}

    public function assertReady(): void
    {
        $this->movement->assertReady();
        if (!class_exists(I13HppValuationMath::class)) throw new RuntimeException('I13 math unavailable.');
    }

    public function outlets(?string $scope): array { return $this->movement->outlets($scope); }

    public function preview(string $outletId, string $from, string $to, int $part): array
    {
        $this->assertReady();
        $quantity = $this->movement->preview($outletId, $from, $to, $part);
        $days = $quantity['days']; $quantityRows = []; $names = []; $valuedRows = []; $dayDetails = [];
        $warnings = $quantity['warnings'] ?? [];
        foreach ($quantity['items'] as $item) {
            $id = (string) $item['sku_id'];
            $names[$id] = [
                'sku_id' => $id, 'sku_code' => (string) ($item['sku_code'] ?? ''),
                'sku_name' => (string) ($item['sku_name'] ?? ''), 'base_uom' => (string) ($item['base_uom'] ?? ''),
                'par_stock_qty' => $item['par_stock_qty'] ?? null,
                'in_active_par' => (bool) ($item['in_active_par'] ?? false),
                'quantity_reconciled' => (bool) ($item['quantity_reconciled'] ?? false),
                'actual_now_qty' => $item['actual_now_qty'] ?? null,
            ];
            foreach ($item['days'] as $day) $quantityRows[(string) $day['date']][$id] = $day;
        }
        if (count($names) > self::MAX_SKUS) throw new RuntimeException('I13 SKU safety limit exceeded.');
        $dayFingerprints = [];
        foreach ($days as $index => $day) {
            $date = (string) $day['date'];
            $dayDetails[$index] = [
                'date' => $date, 'status' => $day['status'],
                'stock_opname_id' => $day['stock_opname_id'],
                'i12_source_fingerprint' => $day['source_fingerprint'],
                'i10_source_fingerprint' => null,
                'i10_ready_for_financial_use' => false,
                'warnings' => (array) ($day['warnings'] ?? []),
            ];
            if (!in_array($day['status'], ['read', 'partial'], true) || empty($day['stock_opname_id'])) {
                $warnings[] = $date.':I12_DAY_NOT_READY';
                continue;
            }
            $source = $this->valueCogs->preview($outletId, (string) $day['stock_opname_id'], 1, self::MAX_SKUS + 1);
            if ($source['date'] !== $date || ($source['opening_date'] ?? null) !==
                (new \DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d') ||
                (int) ($source['inventory_total_rows'] ?? -1) !== count($source['items']) ||
                count($source['items']) > self::MAX_SKUS) {
                throw new RuntimeException('I10 daily cost source incomplete/mismatched.');
            }
            if (!hash_equals((string) $day['source_fingerprint'], (string) $source['source_fingerprint'])) {
                throw new RuntimeException('I12/I10 source changed during valuation preview.');
            }
            $dayFingerprints[$date] = $source['source_fingerprint'];
            $dayDetails[$index]['i10_source_fingerprint'] = $source['source_fingerprint'];
            $dayDetails[$index]['i10_ready_for_financial_use'] = (bool) ($source['ready_for_financial_use'] ?? false);
            foreach ($source['items'] as $sku) {
                $id = (string) ($sku['sku_id'] ?? '');
                if ($id === '' || !isset($quantityRows[$date][$id]) || !isset($names[$id])) {
                    $warnings[] = $date.':UNEXPECTED_I10_SKU:'.$id;
                    continue;
                }
                if (!I13HppValuationMath::qtySourceMatches($quantityRows[$date][$id], $sku)) {
                    $warnings[] = $date.':I12_I10_QUANTITY_DISAGREEMENT:'.$id;
                    continue;
                }
                $sku['stock_opname_id'] = $day['stock_opname_id'];
                $valuedRows[$id][$date] = I13HppValuationMath::day($sku, $date, (string) $source['source_fingerprint']);
            }
            foreach ($quantityRows[$date] ?? [] as $id => $qrow) {
                if (!isset($valuedRows[$id][$date])) $warnings[] = $date.':VALUATION_SKU_MISSING_OR_MISMATCH:'.$id;
            }
        }
        $items = []; $expectedDays = count($days);
        foreach ($names as $id => $identity) {
            $perDay = $valuedRows[$id] ?? [];
            ksort($perDay, SORT_STRING);
            if (!$perDay) {
                $items[] = [...$identity, ...array_fill_keys(['opening_value', 'closing_value',
                    ...I13HppValuationMath::FLOW, 'monetary_delta_value', 'cost_begin', 'cost_end', 'cost_source_end'], null),
                    'days' => [], 'warnings' => ['SKU_HAS_NO_VERIFIABLE_COST_DAYS'], 'monetary_reconciled' => false];
                $warnings[] = 'SKU_HAS_NO_VERIFIABLE_COST_DAYS:'.$id;
                continue;
            }
            $result = I13HppValuationMath::aggregate($id, array_values($perDay));
            if (count($perDay) !== $expectedDays) {
                $result['warnings'][] = 'SKU_NOT_VALUED_EVERY_DAY';
                $result['monetary_reconciled'] = false;
            }
            if (!$identity['quantity_reconciled']) {
                $result['warnings'][] = 'I12_QUANTITY_UNRECONCILED';
                $result['monetary_reconciled'] = false;
            }
            $result['warnings'] = array_values(array_unique($result['warnings']));
            sort($result['warnings'], SORT_STRING);
            foreach ($result['warnings'] as $w) $warnings[] = $id.':'.$w;
            $items[] = [...$identity, ...$result];
        }
        usort($items, static fn ($a, $b) => strcmp($a['sku_code'].'|'.$a['sku_id'], $b['sku_code'].'|'.$b['sku_id']));
        $summary = [];
        foreach (['opening_value', ...I13HppValuationMath::FLOW, 'closing_value', 'monetary_delta_value'] as $field) {
            $summary[$field] = I13HppValuationMath::sum($items, $field);
        }
        $warnings = array_values(array_unique($warnings)); sort($warnings, SORT_STRING);
        $ready = (bool) $quantity['quantity_reconciled'] && $warnings === [] && $items !== [] &&
            collect($items)->every(static fn ($row) => (bool) $row['monetary_reconciled']) &&
            collect($dayDetails)->every(static fn ($d) => $d['status'] === 'read');
        $fingerprint = hash('sha256', json_encode([
            'engine' => 'erp-v10-i13-hpp-stock-valuation-v1',
            'outlet' => $outletId, 'from' => $from, 'to' => $to, 'part' => $part,
            'i12' => $quantity['source_fingerprint'], 'i10' => $dayFingerprints,
            'summary' => $summary, 'items' => $items,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return [
            'engine' => 'erp-v10-i13-hpp-stock-valuation-v1', 'read_only' => true,
            'outlet_id' => $outletId, 'from' => $from, 'to' => $to,
            'part' => $part, 'total_parts' => $quantity['total_parts'],
            'part_from' => $quantity['part_from'], 'part_to' => $quantity['part_to'],
            'range_anchor_fingerprint' => $quantity['range_anchor_fingerprint'],
            'i12_source_fingerprint' => $quantity['source_fingerprint'],
            'source_fingerprint' => $fingerprint,
            'monetary_reconciled' => $ready, 'ready_for_posting' => false,
            'warnings' => $warnings,
            'coverage' => ['days_expected' => $expectedDays,
                'days_valued' => count(array_filter($dayDetails, static fn ($d) => $d['i10_source_fingerprint'] !== null)),
                'sku_rows' => count($items), 'warnings_count' => count($warnings)],
            'days' => $dayDetails, 'items' => $items, 'summary' => $summary,
            'notes' => [
                'Stock values are remeasured using each day-end I10 canonical unit cost; not historical invoice cost.',
                'Unit-cost changes between days appear as revaluation_value, not Stock Variance.',
                'Rounding adjustments are explicit and fail when greater than five cents per SKU/day.',
                'Opening/closing are balances; other fields are flows. No quantity aggregation across different UOM.',
                'I13 is a read-only valuation preview; no journal, inventory mutation or posting authorization.',
                'Chunks are not an atomic DB snapshot. Reload if a source fingerprint changes.',
            ],
        ];
    }

    public function sources(string $outletId, string $opnameId, string $skuId, string $expectedFp): array
    {
        $this->assertReady();
        $source = $this->valueCogs->preview($outletId, $opnameId, 1, self::MAX_SKUS + 1);
        if (!hash_equals((string) $source['source_fingerprint'], $expectedFp)) {
            throw new \DomainException('STALE_FINGERPRINT');
        }
        $row = collect($source['items'])->firstWhere('sku_id', $skuId);
        if (!$row) throw new \DomainException('SKU_NOT_IN_OPNAME');
        $row['stock_opname_id'] = $opnameId;
        $valuation = I13HppValuationMath::day($row, (string) $source['date'], $expectedFp);
        return ['outlet_id' => $outletId, 'sku_id' => $skuId, 'stock_opname_id' => $opnameId,
            'source_fingerprint' => $expectedFp, 'valuation' => $valuation,
            'transaction_sources' => $this->movement->sources($outletId, $opnameId, $skuId, $expectedFp),
            'read_only' => true];
    }
}
