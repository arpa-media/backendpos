<?php

declare(strict_types=1);
namespace App\Services\Cogs\V10;

use DomainException;

/** All monetary math is exact cents; I13 rounding bridges are never hidden. */
final class I14HppValueMath
{
    public const CASH = ['opening_value','os_value','wh_value','item_sold_signed_value',
        'other_movement_signed_value','spoil_value','residual_variance_value','surplus_value',
        'revaluation_value','rounding_adjustment_value','closing_value','monetary_delta_value'];

    public static function money(mixed $value): ?string
    {
        if ($value === null || !is_string($value) && !is_int($value)) return null;
        try { return I13HppValuationMath::money($value); }
        catch (\Throwable) { return null; }
    }
    public static function add(?string ...$values): ?string
    {
        $sum = '0.00';
        foreach ($values as $value) {
            if ($value === null || self::money($value) === null) return null;
            $sum = I13HppValuationMath::add($sum, $value);
        }
        return $sum;
    }
    public static function sub(?string $a, ?string $b): ?string
    {
        return $a === null || $b === null ? null : I13HppValuationMath::sub($a,$b);
    }
    public static function negate(?string $v): ?string { return $v === null ? null : self::sub('0.00',$v); }

    /** Source I09 uses immutable historical expense cost; I13 uses date-end inventory remeasurement. */
    public static function summarize(array $i13, array $i09): array
    {
        $m = $i13['summary'] ?? [];
        $a = $i09['summary'] ?? [];
        $result = [];
        foreach (self::CASH as $key) $result[$key] = self::money($m[$key] ?? null);
        $result['canonical_consumption_value'] = self::negate($result['item_sold_signed_value']);
        $result['historical_sold_hpp_value'] = self::money($a['original_hpp_value'] ?? null);
        $result['allocated_variance_hpp_value'] = self::money($a['allocated_variance_value'] ?? null);
        $result['actual_recipe_hpp_value'] = self::money($a['adjusted_hpp_value'] ?? null);
        $result['hpp_cost_basis_bridge'] = self::sub($result['historical_sold_hpp_value'], $result['canonical_consumption_value']);
        $result['hpp_allocation_difference'] = self::sub($result['actual_recipe_hpp_value'],
            self::add($result['historical_sold_hpp_value'], $result['allocated_variance_hpp_value']));
        $result['variance_allocation_difference'] = self::sub($result['residual_variance_value'],
            $result['allocated_variance_hpp_value']);
        $result['cogs_plus_variance_canonical'] = self::add($result['canonical_consumption_value'], $result['residual_variance_value']);
        $result['inventory_bridge_balance'] = self::sub($result['closing_value'], self::add(
            $result['opening_value'], $result['os_value'], $result['wh_value'],
            $result['item_sold_signed_value'], $result['other_movement_signed_value'],
            self::negate($result['spoil_value']), self::negate($result['residual_variance_value']),
            $result['surplus_value'], $result['revaluation_value'], $result['rounding_adjustment_value']));
        return $result;
    }
    public static function row(array $r): array
    {
        $output = ['sku_id' => (string) ($r['sku_id'] ?? ''), 'sku_code' => (string) ($r['sku_code'] ?? ''),
            'sku_name' => (string) ($r['sku_name'] ?? ''), 'base_uom' => (string) ($r['base_uom'] ?? ''),
            'par_stock_qty' => $r['par_stock_qty'] ?? null, 'quantity_reconciled' => (bool) ($r['quantity_reconciled'] ?? false),
            'monetary_reconciled' => (bool) ($r['monetary_reconciled'] ?? false),
            'unit_cost' => $r['cost_end'] ?? null, 'cost_source' => $r['cost_source_end'] ?? null,
            'warnings' => $r['warnings'] ?? []];
        foreach (self::CASH as $key) $output[$key] = self::money($r[$key] ?? null);
        $output['canonical_hpp_and_variance'] = self::add(self::negate($output['item_sold_signed_value']), $output['residual_variance_value']);
        return $output;
    }
    public static function journal(string $cogsAccount, string $varianceAccount, string $inventoryAccount,
        ?string $base, ?string $variance): array
    {
        if ($base === null || $variance === null) return ['lines' => [], 'debit' => null, 'credit' => null, 'balanced' => false];
        if (ExactDecimal::compare($base, '0.00', 2) < 0 || ExactDecimal::compare($variance,'0.00',2) < 0)
            throw new DomainException('HPP cannot be negative.');
        $total = self::add($base,$variance);
        $lines = [
            ['purpose' => 'consumption', 'account_id' => $cogsAccount, 'debit' => $base, 'credit' => '0.00'],
            ['purpose' => 'variance', 'account_id' => $varianceAccount, 'debit' => $variance, 'credit' => '0.00'],
            ['purpose' => 'inventory', 'account_id' => $inventoryAccount, 'debit' => '0.00', 'credit' => $total],
        ];
        return ['lines' => $lines, 'debit' => $total, 'credit' => $total, 'balanced' => $total !== '0.00'];
    }
    public static function hash(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
