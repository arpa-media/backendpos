<?php

namespace App\Services\Cogs\V10;

/**
 * Small nonnegative decimal arithmetic helper without floating point or BCMath.
 * Input is a plain decimal string, output is a fixed-scale decimal string.
 * Round-half-up is applied only at the requested output scale.
 */
final class ExactDecimal
{
    public static function normalize(string|int $value, int $scale = 8): string
    {
        $raw = trim((string) $value);
        if (! preg_match('/^(?:0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $raw)) {
            throw new \InvalidArgumentException('Decimal must be a nonnegative plain decimal string.');
        }
        if ($scale < 0 || $scale > 16) {
            throw new \InvalidArgumentException('Invalid decimal scale.');
        }
        [$whole, $fraction] = array_pad(explode('.', $raw, 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';
        $fraction = str_pad($fraction, $scale + 1, '0');
        $fixed = $whole . substr($fraction, 0, $scale);
        if (($fraction[$scale] ?? '0') >= '5') {
            $fixed = self::plusOne($fixed);
        }
        $fixed = ltrim($fixed, '0') ?: '0';
        $integerLength = strlen($fixed) - $scale;
        if ($integerLength > 16) {
            throw new \InvalidArgumentException('Decimal exceeds 16 integer digits (DECIMAL(24,8)).');
        }
        if ($scale === 0) {
            return $fixed;
        }
        $fixed = str_pad($fixed, $scale + 1, '0', STR_PAD_LEFT);
        return substr($fixed, 0, -$scale).'.'.substr($fixed, -$scale);
    }

    public static function multiply(string|int $a, string|int $b, int $scale = 8): string
    {
        [$digitsA, $fractionA] = self::parts($a);
        [$digitsB, $fractionB] = self::parts($b);
        return self::rescaleInteger(self::multiplyIntegers($digitsA, $digitsB), $fractionA + $fractionB, $scale);
    }

    public static function add(string|int $a, string|int $b, int $scale = 8): string
    {
        $left = str_replace('.', '', self::normalize($a, $scale));
        $right = str_replace('.', '', self::normalize($b, $scale));
        $left = str_pad($left, max(strlen($left), strlen($right)), '0', STR_PAD_LEFT);
        $right = str_pad($right, strlen($left), '0', STR_PAD_LEFT);
        $carry = 0;
        $result = '';
        for ($i = strlen($left) - 1; $i >= 0; $i--) {
            $n = (int) $left[$i] + (int) $right[$i] + $carry;
            $result = (string) ($n % 10).$result;
            $carry = intdiv($n, 10);
        }
        if ($carry > 0) {
            $result = (string) $carry.$result;
        }
        return self::rescaleInteger($result, $scale, $scale);
    }

    public static function greaterThanZero(string|int $value): bool
    {
        [$digits] = self::parts($value);
        return trim($digits, '0') !== '';
    }

    public static function compare(string|int $a, string|int $b, int $scale = 8): int
    {
        $one = ltrim(str_replace('.', '', self::normalize($a, $scale)), '0') ?: '0';
        $two = ltrim(str_replace('.', '', self::normalize($b, $scale)), '0') ?: '0';
        return strlen($one) <=> strlen($two) ?: strcmp($one, $two);
    }

    private static function parts(string|int $value): array
    {
        $raw = trim((string) $value);
        if (! preg_match('/^(?:0|[1-9][0-9]*)(?:\.([0-9]+))?$/D', $raw, $m)) {
            throw new \InvalidArgumentException('Invalid decimal input.');
        }
        $frac = $m[1] ?? '';
        return [ltrim(str_replace('.', '', $raw), '0') ?: '0', strlen($frac)];
    }

    private static function multiplyIntegers(string $a, string $b): string
    {
        if ($a === '0' || $b === '0') {
            return '0';
        }
        $digits = array_fill(0, strlen($a) + strlen($b), 0);
        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            for ($j = strlen($b) - 1; $j >= 0; $j--) {
                $idx = $i + $j + 1;
                $sum = ((int) $a[$i] * (int) $b[$j]) + $digits[$idx];
                $digits[$idx] = $sum % 10;
                $digits[$idx - 1] += intdiv($sum, 10);
            }
        }
        return ltrim(implode('', $digits), '0') ?: '0';
    }

    private static function rescaleInteger(string $digits, int $inputScale, int $outputScale): string
    {
        if ($inputScale > $outputScale) {
            $cut = $inputScale - $outputScale;
            $digits = str_pad($digits, $cut + 1, '0', STR_PAD_LEFT);
            $remainder = substr($digits, -$cut);
            $digits = substr($digits, 0, -$cut) ?: '0';
            if (($remainder[0] ?? '0') >= '5') {
                $digits = self::plusOne($digits);
            }
        } elseif ($inputScale < $outputScale) {
            $digits .= str_repeat('0', $outputScale - $inputScale);
        }
        $digits = ltrim($digits, '0') ?: '0';
        if (strlen($digits) > 16 + $outputScale) {
            throw new \InvalidArgumentException('Decimal result exceeds DB column precision.');
        }
        if ($outputScale === 0) {
            return $digits;
        }
        $digits = str_pad($digits, $outputScale + 1, '0', STR_PAD_LEFT);
        return substr($digits, 0, -$outputScale).'.'.substr($digits, -$outputScale);
    }

    private static function plusOne(string $digits): string
    {
        $carry = 1;
        for ($i = strlen($digits) - 1; $i >= 0 && $carry; $i--) {
            $n = ((int) $digits[$i]) + $carry;
            $digits[$i] = (string) ($n % 10);
            $carry = intdiv($n, 10);
        }
        return $carry ? '1'.$digits : $digits;
    }
}
