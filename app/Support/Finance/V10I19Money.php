<?php
namespace App\Support\Finance;

use InvalidArgumentException;

/** Integer-cent arithmetic to avoid PHP floating point drift in reconciliations. */
final class V10I19Money
{
    public static function cents(mixed $value): int
    {
        $raw = trim((string) ($value ?? '0'));
        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $raw, $parts)) {
            throw new InvalidArgumentException('Invalid monetary value.');
        }
        $whole = ltrim($parts[2], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad($parts[3] ?? '', 3, '0');
        // Finance journal amounts are stored at two decimals; never silently round unknown fractions.
        if (trim(substr($parts[3] ?? '', 2), '0') !== '') {
            throw new InvalidArgumentException('Unexpected sub-cent journal amount.');
        }
        if (strlen($whole) > 15) throw new InvalidArgumentException('Money exceeds safe integer range.');
        $cents = (int) $whole * 100 + (int) substr($fraction, 0, 2);
        if ($cents > PHP_INT_MAX) throw new InvalidArgumentException('Money exceeds safe integer range.');
        return ($parts[1] === '-' ? -$cents : $cents);
    }

    public static function display(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $digits = (string) abs($cents);
        if (strlen($digits) < 3) $digits = str_pad($digits, 3, '0', STR_PAD_LEFT);
        return $sign.substr($digits, 0, -2).'.'.substr($digits, -2);
    }

    public static function signed(string $normal, int $debit, int $credit): int
    {
        return strtoupper($normal) === 'CREDIT' ? $credit - $debit : $debit - $credit;
    }
}
