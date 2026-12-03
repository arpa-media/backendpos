<?php

namespace App\Support\ErpV11;

use InvalidArgumentException;

/** Pure, deterministic IDR arithmetic. No database or posting side effects. */
final class I23AuditRules
{
    public static function cents(string|int $amount): int
    {
        $value = (string) $amount;
        if (!preg_match('/^(-?)(0|[1-9][0-9]{0,14})(?:\.([0-9]{1,2}))?$/D', $value, $matches)) {
            throw new InvalidArgumentException('Invalid money amount; supply plain decimals with at most two fractional digits.');
        }
        $fraction = str_pad($matches[3] ?? '', 2, '0');
        $cents = (int) $matches[2] * 100 + (int) $fraction;
        return ($matches[1] === '-') ? -$cents : $cents;
    }

    public static function equal(string|int $left, string|int $right): bool
    {
        return self::cents($left) === self::cents($right);
    }

    /** True only for a positive journal with equal debit and credit. */
    public static function journalBalanced(string|int $debit, string|int $credit): bool
    {
        return self::cents($debit) > 0 && self::equal($debit, $credit);
    }

    public static function settlementBalanced(string|int $gross, string|int $bank, string|int $mdr, string|int $admin): bool
    {
        return self::cents($gross) > 0
            && self::cents($bank) >= 0 && self::cents($mdr) >= 0 && self::cents($admin) >= 0
            && self::cents($gross) === (self::cents($bank) + self::cents($mdr) + self::cents($admin));
    }

    public static function isBusinessDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    public static function validCompany(string $company): bool
    {
        return in_array(strtoupper($company), ['ALL', 'BKJB', 'MDMF', 'APB'], true);
    }
}
