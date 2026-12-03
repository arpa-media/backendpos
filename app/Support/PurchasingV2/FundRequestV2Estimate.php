<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

use InvalidArgumentException;

/** Exact base-10 arithmetic without floating-point rounding for draft estimates. */
final class FundRequestV2Estimate
{
    public static function item(string $qty, string $price): array
    {
        $q = self::decimal($qty, 6, 4, false);
        $p = self::decimal($price, 12, 2, true);
        $qUnits = self::units($q, 4);
        $cents = self::units($p, 2);
        $product = self::multiply($qUnits, $cents);
        // Money rounded half up to nearest cent: (qty * 10^4 * price cents) / 10^4.
        $product = str_pad($product, 5, '0', STR_PAD_LEFT);
        $whole = substr($product, 0, -4);
        $fraction = substr($product, -4);
        if ($fraction[0] >= '5') $whole = self::add($whole, '1');
        return ['qty' => self::formatScaled($qUnits, 4), 'price' => self::formatScaled($cents, 2),
            'total' => self::formatScaled($whole, 2)];
    }

    public static function quantity(string $qty): string
    {
        return self::formatScaled(self::units(self::decimal($qty, 6, 4, false), 4), 4);
    }

    /** Sum decimal currency strings exactly. */
    public static function sum(array $values): string
    {
        $total = '0';
        foreach ($values as $value) $total = self::add($total, self::units(self::decimal((string) $value, 18, 2, true), 2));
        if (strlen($total) > 20) throw new InvalidArgumentException('Total estimasi melebihi kapasitas penyimpanan.');
        return self::formatScaled($total, 2);
    }

    private static function decimal(string $value, int $integerDigits, int $scale, bool $allowZero): string
    {
        $value = trim($value);
        if (preg_match('/^\d{1,' . $integerDigits . '}(?:\.\d{1,' . $scale . '})?$/D', $value) !== 1) {
            throw new InvalidArgumentException('Format angka Qty atau estimasi harga tidak valid. Gunakan titik desimal.');
        }
        if (!$allowZero && (float) $value <= 0) {
            throw new InvalidArgumentException('Qty harus lebih besar dari nol.');
        }
        return $value;
    }

    private static function units(string $decimal, int $scale): string
    {
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');
        return ltrim($whole . str_pad($fraction, $scale, '0'), '0') ?: '0';
    }

    private static function formatScaled(string $units, int $scale): string
    {
        $units = str_pad(ltrim($units, '0') ?: '0', $scale + 1, '0', STR_PAD_LEFT);
        return substr($units, 0, -$scale) . '.' . substr($units, -$scale);
    }

    private static function multiply(string $a, string $b): string
    {
        $digits = array_fill(0, strlen($a) + strlen($b), 0);
        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            for ($j = strlen($b) - 1; $j >= 0; $j--) {
                $index = $i + $j + 1;
                $value = ((int) $a[$i]) * ((int) $b[$j]) + $digits[$index];
                $digits[$index] = $value % 10;
                $digits[$index - 1] += intdiv($value, 10);
            }
        }
        return ltrim(implode('', $digits), '0') ?: '0';
    }

    private static function add(string $a, string $b): string
    {
        $carry = 0;
        $result = '';
        for ($i = strlen($a) - 1, $j = strlen($b) - 1; $i >= 0 || $j >= 0 || $carry; $i--, $j--) {
            $sum = ($i >= 0 ? (int) $a[$i] : 0) + ($j >= 0 ? (int) $b[$j] : 0) + $carry;
            $carry = intdiv($sum, 10);
            $result = (string) ($sum % 10) . $result;
        }
        return ltrim($result, '0') ?: '0';
    }
}
