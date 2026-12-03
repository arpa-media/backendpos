<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Company-aware read resolver. No writes and no legacy fallback.
 * Reuse in a separately approved future journal writer cutover.
 */
final class CompanyCoaAccountResolver
{
    public const MASTER = 'finance_v11_company_coas';
    public const COMPANIES = ['BKJB', 'MDMF', 'APB'];

    public function activePostableAccount(string $company, string $companyCoaId): array
    {
        $company = strtoupper(trim($company));
        $companyCoaId = trim($companyCoaId);
        if (!in_array($company, self::COMPANIES, true) || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $companyCoaId)) {
            throw ValidationException::withMessages(['company_coa_id' => ['Pilihan akun perusahaan tidak valid.']]);
        }
        if (!Schema::hasTable(self::MASTER)) {
            throw ValidationException::withMessages(['company_coa_id' => ['Daftar akun perusahaan belum tersedia.']]);
        }

        $record = DB::table(self::MASTER)->where('company_code', $company)
            ->where('id', $companyCoaId)->where('is_active', true)
            ->where('is_header', false)->where('is_postable', true)
            ->first(['id', 'company_code', 'code', 'name', 'account_type', 'normal_balance']);

        if (!$record || trim((string) $record->normal_balance) === '') {
            // Includes cross-company guesses: never reveal whether the ID exists under another PT.
            throw ValidationException::withMessages(['company_coa_id' => ['Akun tidak aktif, bukan akun transaksi, atau tidak tersedia untuk PT ini.']]);
        }

        return [
            'company_coa_id' => (string) $record->id,
            'company_code' => (string) $record->company_code,
            'account_code' => (string) $record->code,
            'account_name' => (string) $record->name,
            'account_type' => (string) $record->account_type,
            'normal_balance' => (string) $record->normal_balance,
        ];
    }
}
