<?php

namespace App\Services\Finance;

use App\Services\ErpRaV1\I18CTreasuryBankService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * F12-B: explicit V11 account identity. No code/name similarity fallback.
 * Legacy references are source evidence only, never GP account identities.
 */
final class FinanceF12BNativeCoaService
{
    public function account(string $company, string $id, array $types): object
    {
        $row = DB::table('finance_v11_company_coas')
            ->where('company_code', strtoupper($company))->where('id', $id)
            ->where('is_active', true)->where('is_postable', true)->where('is_header', false)
            ->first(['id', 'code', 'name', 'account_type', 'normal_balance']);
        if (!$row || !in_array(strtoupper((string) $row->account_type), $types, true)
            || !in_array(strtoupper((string) $row->normal_balance), ['DEBIT', 'CREDIT'], true)) {
            throw new InvalidArgumentException('CoA V11 tidak aktif/postable, salah PT, atau kategori tidak cocok.');
        }
        return $row;
    }

    /** A single, active, pre-approved physical/account crosswalk is mandatory. */
    public function bridge(string $company, string $legacyId, array $types): object
    {
        if ($legacyId === '') throw new InvalidArgumentException('Akun sumber belum dipilih.');
        $links = DB::table('finance_v11_i10_coa_gl_bridges')
            ->where('company_code', strtoupper($company))
            ->where('legacy_coa_id', $legacyId)->limit(2)
            ->get(['v11_coa_id', 'is_active']);
        if ($links->count() !== 1 || !(bool) $links->first()->is_active) {
            throw new InvalidArgumentException('Mapping CoA V11 sumber belum unik/aktif; periksa Mapping CoA.');
        }
        return $this->account($company, (string) $links->first()->v11_coa_id, $types);
    }

    public function treasury(string $company, string $id, string $expectedType): object
    {
        if ($id === '') throw new InvalidArgumentException('Rekening Treasury wajib dipilih.');
        $row = DB::table('finance_treasury_accounts')->where('company_code', strtoupper($company))
            ->where('id', $id)->where('account_type', $expectedType)
            ->where('is_active', true)->first(['id','finance_coa_id']);
        if (!$row) throw new InvalidArgumentException('Rekening Treasury tidak aktif/berbeda PT atau salah jenis.');
        if ($expectedType === 'BANK') {
            $linked = app(I18CTreasuryBankService::class)->assertReady($company, $id);
            if ((string) $linked['legacy_coa_id'] !== (string) $row->finance_coa_id)
                throw new InvalidArgumentException('Identitas rekening BANK berubah; verifikasi ulang.');
            return $this->account($company, (string) $linked['v11_coa_id'], ['ASSET']);
        }
        if ($expectedType !== 'CASH') throw new InvalidArgumentException('Jenis rekening Treasury tidak dikenal.');
        return $this->bridge($company, (string) $row->finance_coa_id, ['ASSET']);
    }

    public function expense(string $company, ?string $nativeId, ?string $legacyId): object
    {
        $types = ['EXPENSE', 'OTHER_EXPENSE', 'COGS'];
        if ($nativeId) return $this->account($company, $nativeId, $types);
        // Pre-F12 expense history: allow ONLY an explicit 1:1 bridge, never name/code matching.
        return $this->bridge($company, (string) $legacyId, $types);
    }

    public function pettyCash(string $company, string $outlet): object
    {
        $rows = DB::table('finance_v11_i18_maps')->where('company_code', strtoupper($company))
            ->where('outlet_id', $outlet)->where('role', 'PETTY_CASH')
            ->where('is_active', true)->limit(2)->get(['v11_coa_id']);
        if ($rows->count() !== 1)
            throw new InvalidArgumentException('Mapping PETTY_CASH V11 per outlet wajib unik dan aktif.');
        return $this->account($company, (string) $rows->first()->v11_coa_id, ['ASSET']);
    }
}
