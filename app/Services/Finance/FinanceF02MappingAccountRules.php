<?php

declare(strict_types=1);

namespace App\Services\Finance;

/**
 * Account-type guard for the V11 I09 mapper. No automatic account selection.
 * Contra accounts (DISCOUNT/ROUNDING) deliberately support multiple types.
 */
final class FinanceF02MappingAccountRules
{
    public const ROLES = [
        'PAYMENT_RECEIVABLE' => ['label' => 'Piutang Penjualan', 'types' => ['ASSET']],
        'PAYMENT_BANK' => ['label' => 'Bank Penerimaan H+1', 'types' => ['ASSET']],
        'PAYMENT_MDR_EXPENSE' => ['label' => 'Beban MDR', 'types' => ['EXPENSE', 'OTHER_EXPENSE']],
        'PAYMENT_ADMIN_FEE' => ['label' => 'Beban Administrasi Bank', 'types' => ['EXPENSE', 'OTHER_EXPENSE']],
        'OUTLET_CASH' => ['label' => 'Kas Outlet', 'types' => ['ASSET']],
        'OUTPUT_TAX' => ['label' => 'Utang Pajak Keluaran', 'types' => ['LIABILITY']],
        'SALES_REVENUE' => ['label' => 'Pendapatan Penjualan', 'types' => ['REVENUE']],
        'DISCOUNT' => ['label' => 'Diskon Penjualan', 'types' => ['REVENUE', 'EXPENSE', 'OTHER_EXPENSE']],
        'ROUNDING' => ['label' => 'Pembulatan Penjualan', 'types' => ['REVENUE', 'OTHER_INCOME', 'EXPENSE', 'OTHER_EXPENSE']],
        'STOCK_INVENTORY' => ['label' => 'Persediaan', 'types' => ['ASSET']],
        'STOCK_PAYABLE' => ['label' => 'Utang Persediaan', 'types' => ['LIABILITY']],
        'GENERAL_BANK' => ['label' => 'Bank Umum PT', 'types' => ['ASSET']],
        'GENERAL_EXPENSE' => ['label' => 'Beban Umum PT', 'types' => ['EXPENSE', 'OTHER_EXPENSE']],
        'GENERAL_PAYABLE' => ['label' => 'Utang Umum PT', 'types' => ['LIABILITY']],
    ];

    public static function allows(string $role, string $type, string $name = ''): bool
    {
        if (!isset(self::ROLES[$role])
            || !in_array(strtoupper(trim($type)), self::ROLES[$role]['types'], true)) return false;

        // Reject unequivocally wrong asset functions. Name is an extra safety
        // signal, not an auto-mapping decision (F01 permits account renaming).
        $name = strtoupper(trim($name));
        if (in_array($role, ['PAYMENT_BANK', 'OUTLET_CASH', 'GENERAL_BANK'], true)
            && preg_match('/\b(?:PIUTANG|RECEIVABLE|PERSEDIAAN|INVENTORY|UANG\s+MUKA|PREPAYMENT)\b/u', $name)) return false;
        if ($role === 'PAYMENT_RECEIVABLE'
            && preg_match('/\b(?:BANK|BCA|BRI|BNI|MANDIRI|KAS|CASH|PERSEDIAAN|INVENTORY)\b/u', $name)) return false;
        if ($role === 'STOCK_INVENTORY'
            && preg_match('/\b(?:BANK|BCA|BRI|BNI|MANDIRI|KAS|CASH|PIUTANG|RECEIVABLE)\b/u', $name)) return false;
        return true;
    }
}
