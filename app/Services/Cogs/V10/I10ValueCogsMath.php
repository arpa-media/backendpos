<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use InvalidArgumentException;

/** String-decimal reconciliation for Value COGS. Zero NEVER substitutes missing source data. */
final class I10ValueCogsMath
{
    public static function receiptSplit(string $canonical, string $os, string $wh): bool
    {
        return I08VarianceMath::normalize($canonical) === I08VarianceMath::add($os, $wh);
    }

    /** @return array<string,string> */
    public static function reconcile(string $opening, string $os, string $wh, string $soldSigned,
        string $other, string $spoil, string $residual, string $surplus, string $closing): array
    {
        $receipts = I08VarianceMath::add($os, $wh);
        $pre = I08VarianceMath::add(I08VarianceMath::add($opening, $receipts), I08VarianceMath::add($soldSigned, $other));
        $after = I08VarianceMath::add(I08VarianceMath::subtract(I08VarianceMath::subtract($pre, $spoil), $residual), $surplus);
        return [
            'receipt_qty' => $receipts,
            'expected_pre_spoil' => $pre,
            'expected_after_variance' => $after,
            'delta_to_opname' => I08VarianceMath::subtract($closing, $after),
        ];
    }

    public static function value(string $qty, string $unitCost): string
    {
        if (str_starts_with(I08VarianceMath::normalize($unitCost), '-')) {
            throw new InvalidArgumentException('Negative unit cost');
        }
        return I08VarianceMath::value($qty, $unitCost);
    }

    public static function sumMoney(array $values): ?string
    {
        $total = '0.00';
        foreach ($values as $v) {
            if ($v === null) return null;
            $total = ExactDecimal::add($total, (string) $v, 2);
        }
        return $total;
    }
}
