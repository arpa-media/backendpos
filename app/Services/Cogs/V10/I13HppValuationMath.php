<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use DomainException;

/** Money is a signed string with two decimals, never binary floating point. */
final class I13HppValuationMath
{
    public const FLOW = ['os_value', 'wh_value', 'item_sold_signed_value', 'other_movement_signed_value',
        'spoil_value', 'residual_variance_value', 'surplus_value', 'rounding_adjustment_value', 'revaluation_value'];

    public static function money(string|int $amount): string
    {
        $eight = I08VarianceMath::normalize($amount);
        if (! str_ends_with($eight, '000000')) throw new DomainException('Money has fractional cents.');
        return substr($eight, 0, -6);
    }

    public static function add(string|int $a, string|int $b): string
    {
        return self::money(I08VarianceMath::add(self::money($a), self::money($b)));
    }

    public static function sub(string|int $a, string|int $b): string
    {
        return self::money(I08VarianceMath::subtract(self::money($a), self::money($b)));
    }

    public static function signedCost(string $quantity, string $unitCost): string
    {
        $q = I08VarianceMath::normalize($quantity);
        $cost = I10ValueCogsMath::value($q, $unitCost);
        return str_starts_with($q, '-') && $cost !== '0.00' ? '-'.$cost : $cost;
    }

    public static function qtySourceMatches(array $quantity, array $cost): bool
    {
        foreach (['opening_qty', 'os_qty', 'wh_qty', 'net_sold_consumption_qty', 'other_movement_qty',
            'spoil_qty', 'residual_shortage_qty', 'surplus_qty', 'closing_opname_qty'] as $key) {
            if (! isset($quantity[$key], $cost[$key]) ||
                I08VarianceMath::normalize((string) $quantity[$key]) !==
                I08VarianceMath::normalize((string) $cost[$key])) return false;
        }
        return true;
    }

    /** One I10 canonical SKU daily row. Never substitute missing values with zero. */
    public static function day(array $sku, string $date, string $fingerprint): array
    {
        $required = ['opening_value', 'os_value', 'wh_value', 'sold_valuation_value',
            'spoil_value', 'residual_variance_value', 'surplus_value', 'closing_opname_value'];
        $warnings = (array) ($sku['warnings'] ?? []);
        foreach ($required as $key) if (! isset($sku[$key])) $warnings[] = 'MISSING_MONETARY_SOURCE:'.$key;
        $unit = $sku['unit_cost'] ?? null;
        if ($unit === null || (string) $unit === '') $warnings[] = 'UNIT_COST_NOT_AVAILABLE';
        $costSource = trim((string) ($sku['cost_source'] ?? ''));
        if ($costSource === '' || $costSource === 'unavailable') $warnings[] = 'UNIT_COST_PROVENANCE_UNVERIFIED';
        if ($warnings || $unit === null || count(array_filter($required, fn ($k) => !isset($sku[$k]))) > 0) {
            return ['date' => $date, 'sku_id' => (string) ($sku['sku_id'] ?? ''),
                'stock_opname_id' => $sku['stock_opname_id'] ?? null,
                'source_fingerprint' => $fingerprint, 'unit_cost' => $unit, 'cost_source' => $costSource,
                'opening_qty' => $sku['opening_qty'] ?? null, 'closing_qty' => $sku['closing_opname_qty'] ?? null,
                ...array_fill_keys(['opening_value', 'closing_value', ...self::FLOW], null),
                'warnings' => array_values(array_unique($warnings)), 'valued' => false];
        }
        // The eight I10 monetary fields are explicitly cross-checked against its quantity and canonical cost.
        $checks = ['opening_value' => 'opening_qty', 'os_value' => 'os_qty', 'wh_value' => 'wh_qty',
            'sold_valuation_value' => 'net_sold_consumption_qty', 'spoil_value' => 'spoil_qty',
            'residual_variance_value' => 'residual_shortage_qty', 'surplus_value' => 'surplus_qty',
            'closing_opname_value' => 'closing_opname_qty'];
        foreach ($checks as $valueField => $qtyField) {
            $expected = I10ValueCogsMath::value((string) $sku[$qtyField], (string) $unit);
            if (self::money((string) $sku[$valueField]) !== self::money($expected)) {
                $warnings[] = 'CANONICAL_COST_VALUE_MISMATCH:'.$valueField;
            }
        }
        if ($warnings) return ['date' => $date, 'sku_id' => (string) $sku['sku_id'],
            'stock_opname_id' => $sku['stock_opname_id'] ?? null,
            'source_fingerprint' => $fingerprint, 'unit_cost' => (string) $unit,
            'cost_source' => $costSource,
            'opening_qty' => $sku['opening_qty'] ?? null, 'closing_qty' => $sku['closing_opname_qty'] ?? null,
            ...array_fill_keys(['opening_value', 'closing_value', ...self::FLOW], null),
            'warnings' => array_values(array_unique($warnings)), 'valued' => false];
        $values = [
            'opening_value' => self::money((string) $sku['opening_value']),
            'os_value' => self::money((string) $sku['os_value']),
            'wh_value' => self::money((string) $sku['wh_value']),
            'item_sold_signed_value' => self::signedCost((string) $sku['net_sold_consumption_qty'], (string) $unit),
            'other_movement_signed_value' => self::signedCost((string) $sku['other_movement_qty'], (string) $unit),
            'spoil_value' => self::money((string) $sku['spoil_value']),
            'residual_variance_value' => self::money((string) $sku['residual_variance_value']),
            'surplus_value' => self::money((string) $sku['surplus_value']),
            'closing_value' => self::money((string) $sku['closing_opname_value']),
        ];
        $pre = self::add(self::add(self::add($values['opening_value'], $values['os_value']), $values['wh_value']),
            self::add($values['item_sold_signed_value'], $values['other_movement_signed_value']));
        $post = self::add(self::sub(self::sub($pre, $values['spoil_value']), $values['residual_variance_value']), $values['surplus_value']);
        $rounding = self::sub($values['closing_value'], $post);
        $warnings = [];
        if (ExactDecimal::compare(I08VarianceMath::absolute($rounding), '0.05', 2) > 0) {
            $warnings[] = 'ROUNDING_BRIDGE_EXCEEDS_5_CENTS';
        }
        return ['date' => $date, 'sku_id' => (string) $sku['sku_id'],
            'stock_opname_id' => $sku['stock_opname_id'] ?? null,
            'source_fingerprint' => $fingerprint, 'unit_cost' => (string) $unit, 'cost_source' => $costSource,
            'opening_qty' => $sku['opening_qty'] ?? null, 'closing_qty' => $sku['closing_opname_qty'] ?? null,
            ...$values, 'rounding_adjustment_value' => $rounding, 'revaluation_value' => '0.00',
            'warnings' => $warnings, 'valued' => $warnings === []];
    }

    /** @param array<int,array<string,mixed>> $days */
    public static function aggregate(string $sku, array $days): array
    {
        $first = $days[0] ?? null;
        if (! $first) throw new \InvalidArgumentException('Empty valuation days.');
        $last = null;
        $warnings = [];
        $totals = array_fill_keys(self::FLOW, '0.00');
        foreach ($days as $index => &$day) {
            if ((string) ($day['sku_id'] ?? '') !== $sku) throw new \InvalidArgumentException('Mixed SKU in valuation period.');
            if (!($day['valued'] ?? false)) $warnings[] = 'UNVERIFIED_DAY:'.$day['date'];
            if ($index > 0) {
                $expectedDate = (new \DateTimeImmutable($last['date']))->modify('+1 day')->format('Y-m-d');
                if ($day['date'] !== $expectedDate) $warnings[] = 'NON_CONSECUTIVE_DAILY_VALUATION';
                if (!isset($last['closing_qty'], $day['opening_qty']) ||
                    I08VarianceMath::normalize((string) $last['closing_qty']) !==
                    I08VarianceMath::normalize((string) $day['opening_qty'])) {
                    $warnings[] = 'CROSS_DAY_QUANTITY_MISMATCH';
                }
                if (isset($last['closing_value'], $day['opening_value'])) {
                    $day['revaluation_value'] = self::sub($day['opening_value'], $last['closing_value']);
                } else $day['revaluation_value'] = null;
            }
            foreach (self::FLOW as $field) {
                $totals[$field] = $totals[$field] !== null && isset($day[$field])
                    ? self::add($totals[$field], $day[$field]) : null;
            }
            foreach (($day['warnings'] ?? []) as $w) $warnings[] = $day['date'].':'.$w;
            $last = $day;
        }
        unset($day);
        $opening = $first['opening_value'] ?? null;
        $closing = $last['closing_value'] ?? null;
        $delta = null;
        if ($opening !== null && $closing !== null && ! in_array(null, array_values($totals), true)) {
            $pre = self::add(self::add(self::add($opening, $totals['os_value']), $totals['wh_value']),
                self::add($totals['item_sold_signed_value'], $totals['other_movement_signed_value']));
            $post = self::add(self::add(self::sub(self::sub($pre, $totals['spoil_value']),
                $totals['residual_variance_value']), $totals['surplus_value']),
                self::add($totals['rounding_adjustment_value'], $totals['revaluation_value']));
            $delta = self::sub($closing, $post);
            if ($delta !== '0.00') $warnings[] = 'PERIOD_MONETARY_RECONCILIATION_FAILED';
        }
        $warnings = array_values(array_unique($warnings)); sort($warnings, SORT_STRING);
        return ['sku_id' => $sku, 'opening_value' => $opening, ...$totals,
            'closing_value' => $closing, 'monetary_delta_value' => $delta,
            'days' => $days, 'cost_begin' => $first['unit_cost'] ?? null,
            'cost_end' => $last['unit_cost'] ?? null, 'cost_source_end' => $last['cost_source'] ?? null,
            'warnings' => $warnings, 'monetary_reconciled' => $warnings === [] && $delta === '0.00'];
    }

    public static function sum(array $rows, string $key): ?string
    {
        $value = '0.00';
        foreach ($rows as $row) {
            if (! isset($row[$key])) return null;
            $value = self::add($value, (string) $row[$key]);
        }
        return $value;
    }
}
