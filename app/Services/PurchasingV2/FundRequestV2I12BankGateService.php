<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * I12 fail-closed bank source gate for NEW PO releases in BKJB/MDMF.
 * Pure reads; does not approve a Finance crosswalk, create bank accounts,
 * or rewrite the immutable PO snapshot.
 */
final class FundRequestV2I12BankGateService
{
    public function inspect(string $company, string $treasuryId): array
    {
        $company = strtoupper(trim($company));
        if ($company === 'APB') {
            // Warehouse/APB is an older distinct ledger scope, not part of I11.
            return ['ready' => true, 'reason' => null];
        }
        if (!in_array($company, ['BKJB', 'MDMF'], true) || $treasuryId === '') {
            return $this->blocked('PT atau rekening sumber PO belum valid.');
        }
        foreach (['finance_treasury_accounts', 'finance_chart_of_accounts'] as $table) {
            if (!Schema::hasTable($table)) return $this->blocked('Master Treasury belum tersedia.');
        }
        $bank = DB::table('finance_treasury_accounts as ta')
            ->join('finance_chart_of_accounts as legacy', 'legacy.id', '=', 'ta.finance_coa_id')
            ->where('ta.id', $treasuryId)->where('ta.company_code', $company)
            ->where('ta.is_active', true)->where('ta.account_type', 'BANK')
            ->where('legacy.is_active', true)->where('legacy.is_postable', true)
            ->where('legacy.is_header', false)->where('legacy.account_type', 'ASSET')
            ->first(['ta.finance_coa_id', 'ta.bank_name', 'ta.account_number']);
        if (!$bank) return $this->blocked('Rekening Treasury BANK PT dari snapshot PO belum aktif.');
        if (trim((string) $bank->bank_name) === '' || trim((string) $bank->account_number) === '') {
            return $this->blocked('Identitas bank/nomor rekening sumber belum lengkap di master Treasury Finance.');
        }

        // ERP_RA_V1_I18C_BANK_PT_CUTOVER: PO release uses the same verified PT BANK ledger adapter as Book Transfer.
        try { app(\App\Services\ErpRaV1\I18CTreasuryBankService::class)->assertReady($company, $treasuryId); }
        catch (\Illuminate\Validation\ValidationException $e) {
            return $this->blocked('Rekening sumber belum siap dalam Mapping CoA Perusahaan.');
        }

        $catalog = app(FundRequestV2I11BankCoaCatalogService::class)->forCompany($company);
        if ($catalog['status'] !== 'READY') {
            return $this->blocked('Katalog COA BANK PT belum siap untuk release.');
        }
        $master = (string) $catalog['source'];
        if ($master === 'finance_v1_i03_company_coas') {
            if (!Schema::hasTable('finance_v1_i06_canonical_gl_crosswalks')) {
                return $this->blocked('Approved crosswalk COA V1 belum tersedia.');
            }
            $matched = DB::table('finance_v1_i06_canonical_gl_crosswalks as bridge')
                ->join('finance_v1_i03_company_coas as canonical',
                    'canonical.id', '=', 'bridge.canonical_coa_id')
                ->where('bridge.company_code', $company)
                ->where('canonical.company_code', $company)
                ->where('bridge.legacy_coa_id', (string) $bank->finance_coa_id)
                ->where('bridge.status', 'APPROVED')->where('bridge.is_active', true)
                ->where('canonical.is_active', true)->where('canonical.is_postable', true)
                ->where('canonical.is_header', false)
                ->get(['canonical.code']);
        } elseif ($master === 'finance_v11_company_coas') {
            if (!Schema::hasTable('finance_v11_i10_coa_gl_bridges')) {
                return $this->blocked('Bridge COA V11 belum tersedia.');
            }
            $matched = DB::table('finance_v11_i10_coa_gl_bridges as bridge')
                ->join('finance_v11_company_coas as canonical',
                    'canonical.id', '=', 'bridge.v11_coa_id')
                ->where('bridge.company_code', $company)
                ->where('canonical.company_code', $company)
                ->where('bridge.legacy_coa_id', (string) $bank->finance_coa_id)
                ->where('bridge.is_active', true)
                ->where('canonical.is_active', true)->where('canonical.is_postable', true)
                ->where('canonical.is_header', false)
                ->get(['canonical.code']);
        } else {
            return $this->blocked('Sumber COA BANK PT tidak dikenali.');
        }
        if ($matched->count() !== 1) {
            return $this->blocked('Rekening sumber PO belum memiliki satu crosswalk COA BANK PT yang disetujui.');
        }
        $code = (string) $matched->first()->code;
        $verified = collect($catalog['items'])->filter(static fn (array $row): bool =>
            (string) $row['code'] === $code
            && $row['treasury_mapping'] === 'VERIFIED_BRIDGE'
            && (int) $row['linked_treasury_count'] === 1);
        if ($verified->count() !== 1) {
            return $this->blocked('COA sumber PO belum dipetakan ke tepat satu Treasury BANK aktif pada PT yang sama.');
        }
        return ['ready' => true, 'reason' => null];
    }

    public function assertReady(string $company, string $treasuryId): void
    {
        $state = $this->inspect($company, $treasuryId);
        if (!$state['ready']) throw new DomainException('Release ADVANCE ditahan: '.$state['reason']);
    }

    private function blocked(string $reason): array
    {
        return ['ready' => false, 'reason' => $reason];
    }
}
