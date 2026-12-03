<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

/** Exact decimal, money-only monthly waterfall, no float or silent null => zero coercion. */
final class I11MonthlyCogsMath
{
    public const FIELDS = [
        'opening' => 'opening_value', 'outlet_shopping' => 'os_value',
        'warehouse' => 'wh_value', 'item_sold' => 'sold_valuation_value',
        'spoil' => 'spoil_value', 'variance' => 'residual_variance_value',
        'surplus' => 'surplus_value', 'closing' => 'closing_opname_value',
    ];

    /** @return array<string,?string> */
    public static function blank(): array
    {
        return array_fill_keys(array_keys(self::FIELDS), null);
    }

    /** @return array{groups:array<string,array<string,?string>>,total:array<string,?string>,unclassified:array,unvalued:array} */
    public static function split(array $rows, array $divisionBySku): array
    {
        $groups = ['BAR' => array_fill_keys(array_keys(self::FIELDS), []),
            'KITCHEN' => array_fill_keys(array_keys(self::FIELDS), [])];
        $unknown = []; $unvalued = [];
        foreach ($rows as $row) {
            $sku = (string) ($row['sku_id'] ?? '');
            $division = $divisionBySku[$sku] ?? null;
            if (! in_array($division, ['BAR', 'KITCHEN'], true)) {
                $unknown[] = $sku;
                continue;
            }
            foreach (self::FIELDS as $label => $source) {
                $value = $row[$source] ?? null;
                if ($value === null || $value === '') {
                    $unvalued[] = $sku.':'.$label;
                    $groups[$division][$label][] = null;
                } else {
                    $groups[$division][$label][] = ExactDecimal::normalize((string) $value, 2);
                }
            }
        }
        $out = []; $total = [];
        foreach ($groups as $division => $byField) {
            foreach ($byField as $field => $vals) {
                $out[$division][$field] = I10ValueCogsMath::sumMoney($vals);
            }
        }
        foreach (array_keys(self::FIELDS) as $field) {
            $total[$field] = ($out['BAR'][$field] === null || $out['KITCHEN'][$field] === null || $unknown)
                ? null : ExactDecimal::add($out['BAR'][$field], $out['KITCHEN'][$field], 2);
        }
        return ['groups' => $out, 'total' => $total,
            'unclassified' => array_values(array_unique($unknown)),
            'unvalued' => array_values(array_unique($unvalued))];
    }

    public static function sumDays(array $days, string $division, string $field): ?string
    {
        if ($days === []) return null;
        foreach ($days as $day) if (($day['status'] ?? '') !== 'verified') return null;
        // Monthly stock balances are snapshots, NOT sums of daily balances.
        if ($field === 'opening' || $field === 'closing') {
            $boundary = $field === 'opening' ? $days[0] : $days[array_key_last($days)];
            return $boundary['groups'][$division][$field] ?? null;
        }
        $total = '0.00';
        foreach ($days as $day) {
            $amount = $day['groups'][$division][$field] ?? null;
            if ($amount === null) return null;
            $total = ExactDecimal::add($total, (string) $amount, 2);
        }
        return $total;
    }
}
