<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

/**
 * Signed, string-based quantity accounting (8 decimal places). No binary float
 * arithmetic for quantities. Monetary valuation uses ExactDecimal rounding to cents.
 */
final class I08VarianceMath
{
    public const ZERO = '0.00000000';

    public static function normalize(string|int $value): string
    {
        $raw = trim((string) $value);
        if (! preg_match('/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $raw)) {
            throw new \InvalidArgumentException('Quantity must be a plain signed decimal string.');
        }
        $negative = str_starts_with($raw, '-');
        $positive = ExactDecimal::normalize(ltrim($raw, '-'), 8);
        return $negative && $positive !== self::ZERO ? '-'.$positive : $positive;
    }

    public static function add(string|int $left, string|int $right): string
    {
        $a = self::normalize($left);
        $b = self::normalize($right);
        $aNegative = str_starts_with($a, '-');
        $bNegative = str_starts_with($b, '-');
        $aAbs = ltrim($a, '-');
        $bAbs = ltrim($b, '-');
        if ($aNegative === $bNegative) {
            $sum = ExactDecimal::add($aAbs, $bAbs, 8);
            return $aNegative && $sum !== self::ZERO ? '-'.$sum : $sum;
        }
        $cmp = ExactDecimal::compare($aAbs, $bAbs, 8);
        if ($cmp === 0) return self::ZERO;
        $difference = self::subtractPositive($cmp > 0 ? $aAbs : $bAbs, $cmp > 0 ? $bAbs : $aAbs);
        $negative = $cmp > 0 ? $aNegative : $bNegative;
        return $negative ? '-'.$difference : $difference;
    }

    public static function subtract(string|int $left, string|int $right): string
    {
        $r = self::normalize($right);
        if ($r === self::ZERO) return self::normalize($left);
        return self::add($left, str_starts_with($r, '-') ? substr($r, 1) : '-'.$r);
    }

    public static function positive(string|int $value): string
    {
        $v = self::normalize($value);
        return str_starts_with($v, '-') ? self::ZERO : $v;
    }

    public static function absolute(string|int $value): string
    {
        return ltrim(self::normalize($value), '-');
    }

    public static function value(string|int $qty, string|int $unitCost): string
    {
        return ExactDecimal::multiply(self::absolute($qty), ExactDecimal::normalize($unitCost, 8), 2);
    }

    /** Nonnegative difference when greater >= smaller. */
    private static function subtractPositive(string $greater, string $smaller): string
    {
        $a = str_replace('.', '', $greater);
        $b = str_pad(str_replace('.', '', $smaller), strlen($a), '0', STR_PAD_LEFT);
        $borrow = 0;
        $out = '';
        for ($i = strlen($a) - 1; $i >= 0; --$i) {
            $digit = (int) $a[$i] - (int) $b[$i] - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            $out = (string) ($digit < 0 ? $digit + 10 : $digit).$out;
        }
        if ($borrow) throw new \LogicException('Negative subtractPositive result');
        $out = str_pad(ltrim($out, '0') ?: '0', 9, '0', STR_PAD_LEFT);
        return substr($out, 0, -8).'.'.substr($out, -8);
    }

    /**
     * @return array<string,string>
     */
    public static function reconcile(string|int $opening, string|int $receipts,
        string|int $netConsumption, string|int $other, string|int $actual, string|int $spoil): array
    {
        $pre = self::add(self::add($opening, $receipts), self::add($netConsumption, $other));
        $gross = self::positive(self::subtract($pre, $actual));
        $residual = self::positive(self::subtract($gross, $spoil));
        $post = self::subtract($pre, $spoil);
        $surplus = self::positive(self::subtract($actual, $post));
        $net = self::subtract($actual, $post);
        return [
            'expected_pre_spoil' => $pre,
            'expected_post_spoil' => $post,
            'actual_qty' => self::normalize($actual),
            'gross_shortage_qty' => $gross,
            'spoil_qty' => self::normalize($spoil),
            'residual_shortage_qty' => $residual,
            'surplus_qty' => $surplus,
            'net_after_spoil_qty' => $net,
            'balance_check' => self::subtract(self::add($post, $net), $actual),
        ];
    }
}
