<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

/** Pure decimal helpers; no float arithmetic for recipe quantity, including yield division. */
final class I06Quantity
{
    public static function perSold(string $consumptionBase, string $yield): string
    {
        $a = str_replace('.', '', ExactDecimal::normalize($consumptionBase, 8));
        $b = str_replace('.', '', ExactDecimal::normalize($yield, 8));
        if (self::trim($b) === '0') throw new \DomainException('Recipe yield must be positive.');
        // Both source values have 8 fractional digits, so the scale factors cancel.
        [$quotient, $remainder] = self::divideInteger(self::trim($a).str_repeat('0', 8), self::trim($b));
        if (self::cmp(self::double($remainder), self::trim($b)) >= 0) {
            $quotient = self::increment($quotient);
        }
        if (strlen($quotient) > 24) throw new \DomainException('Recipe quantity overflow.');
        return ExactDecimal::normalize(self::render($quotient), 8);
    }

    public static function movement(string $baseQuantity): string
    {
        return ExactDecimal::normalize($baseQuantity, 4);
    }

    public static function total(string $perSold, int $sold): string
    {
        if ($sold <= 0) throw new \DomainException('Sold quantity must be positive.');
        return ExactDecimal::multiply($perSold, $sold, 8);
    }

    private static function render(string $digits): string
    {
        $digits = str_pad($digits, 9, '0', STR_PAD_LEFT);
        return substr($digits, 0, -8).'.'.substr($digits, -8);
    }

    private static function trim(string $n): string { return ltrim($n, '0') ?: '0'; }
    private static function cmp(string $a, string $b): int
    {
        $a = self::trim($a); $b = self::trim($b);
        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }
    private static function subtract(string $a, string $b): string
    {
        if (self::cmp($a, $b) < 0) throw new \LogicException('Negative decimal subtraction.');
        $a = str_split(self::trim($a)); $b = str_pad(self::trim($b), count($a), '0', STR_PAD_LEFT);
        $borrow = 0;
        for ($i = count($a) - 1; $i >= 0; $i--) {
            $n = (int) $a[$i] - (int) $b[$i] - $borrow;
            $borrow = $n < 0 ? 1 : 0;
            $a[$i] = (string) ($n < 0 ? $n + 10 : $n);
        }
        return self::trim(implode('', $a));
    }
    private static function double(string $a): string
    {
        $result = ''; $carry = 0;
        foreach (array_reverse(str_split(self::trim($a))) as $digit) {
            $n = (int) $digit * 2 + $carry;
            $result = ($n % 10).$result; $carry = intdiv($n, 10);
        }
        return self::trim(($carry ? (string) $carry : '').$result);
    }
    private static function increment(string $a): string
    {
        $out = str_split(self::trim($a)); $carry = 1;
        for ($i = count($out) - 1; $i >= 0 && $carry; $i--) {
            $n = (int) $out[$i] + 1;
            $out[$i] = (string) ($n % 10);
            $carry = intdiv($n, 10);
        }
        return ($carry ? '1' : '').implode('', $out);
    }
    private static function divideInteger(string $numerator, string $denominator): array
    {
        $denominator = self::trim($denominator);
        $quotient = ''; $remainder = '0';
        foreach (str_split(self::trim($numerator)) as $digit) {
            $remainder = self::trim($remainder.$digit);
            $q = 0;
            while (self::cmp($remainder, $denominator) >= 0) {
                $remainder = self::subtract($remainder, $denominator);
                if (++$q > 9) throw new \LogicException('Long-division digit overflow.');
            }
            $quotient .= (string) $q;
        }
        return [self::trim($quotient), $remainder];
    }
}
