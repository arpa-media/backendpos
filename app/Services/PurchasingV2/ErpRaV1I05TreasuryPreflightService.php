<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only per-PT diagnostic matching the I11 catalog and I12 PO BankGate.
 * The I12 BankGate remains the sole authoritative gate on actual PO release.
 * No migrations, ledger mutations, account creation or grants.
 */
final class ErpRaV1I05TreasuryPreflightService
{
    private const LIMIT = 200;

    public function inspect(string $company): array
    {
        $company = strtoupper(trim($company));
        if ($company === 'APB') {
            // I12 deliberately exempts Warehouse/APB; never claim crosswalk READY.
            return [
                'company_code' => $company, 'status' => 'NOT_APPLICABLE_TKJ',
                'message' => 'APB menggunakan flow Warehouse dan ledger terpisah; preflight Treasury TKJ BKJB/MDMF tidak berlaku.',
                'summary' => null, 'bank_coas' => [], 'treasury_accounts' => [],
                'partial' => false, 'database_writes' => 0,
            ];
        }
        if (!in_array($company, ['BKJB', 'MDMF'], true)) {
            return $this->unavailable($company, 'INVALID_PT');
        }
        foreach (['finance_treasury_accounts', 'finance_chart_of_accounts'] as $table) {
            if (!Schema::hasTable($table)) return $this->unavailable($company, 'MASTER_TREASURY_MISSING');
        }

        $catalog = app(FundRequestV2I11BankCoaCatalogService::class)->forCompany($company);
        // Source is selected by the same existing I11 catalog as PO I12.
        $master = (string) ($catalog['source'] ?? '');
        $bridges = [];
        if ($master === 'finance_v1_i03_company_coas') {
            if (Schema::hasTable('finance_v1_i06_canonical_gl_crosswalks')) {
                $bridges = DB::table('finance_v1_i06_canonical_gl_crosswalks as bridge')
                    ->join('finance_v1_i03_company_coas as canonical',
                        'canonical.id', '=', 'bridge.canonical_coa_id')
                    ->where('bridge.company_code', $company)->where('canonical.company_code', $company)
                    ->where('bridge.status', 'APPROVED')->where('bridge.is_active', true)
                    ->where('canonical.is_active', true)->where('canonical.is_postable', true)
                    ->where('canonical.is_header', false)
                    ->get(['bridge.legacy_coa_id', 'canonical.code'])->all();
            }
        } elseif ($master === 'finance_v11_company_coas') {
            if (Schema::hasTable('finance_v11_i10_coa_gl_bridges')) {
                $bridges = DB::table('finance_v11_i10_coa_gl_bridges as bridge')
                    ->join('finance_v11_company_coas as canonical',
                        'canonical.id', '=', 'bridge.v11_coa_id')
                    ->where('bridge.company_code', $company)->where('canonical.company_code', $company)
                    ->where('bridge.is_active', true)
                    ->where('canonical.is_active', true)->where('canonical.is_postable', true)
                    ->where('canonical.is_header', false)
                    ->get(['bridge.legacy_coa_id', 'canonical.code'])->all();
            }
        }

        $bridgeByLegacy = [];
        foreach ($bridges as $bridge) {
            $legacy = (string) $bridge->legacy_coa_id;
            $bridgeByLegacy[$legacy][] = (string) $bridge->code;
        }
        $bankCatalogByCode = [];
        $coaRows = [];
        foreach ((array) ($catalog['items'] ?? []) as $coa) {
            $bankCatalogByCode[(string) $coa['code']] = $coa;
            $count = (int) ($coa['linked_treasury_count'] ?? 0);
            $coaRows[] = [
                'code' => (string) $coa['code'], 'name' => (string) $coa['name'],
                'linked_treasury_count' => $count,
                'status' => $count === 0 ? 'NO_TREASURY_BRIDGE'
                    : ($count === 1 ? 'VERIFIED_BRIDGE' : 'MULTIPLE_TREASURY'),
            ];
        }

        $rows = DB::table('finance_treasury_accounts as ta')
            ->leftJoin('finance_chart_of_accounts as legacy', 'legacy.id', '=', 'ta.finance_coa_id')
            ->where('ta.company_code', $company)
            ->orderBy('ta.code')->limit(self::LIMIT + 1)
            ->get([
                'ta.code', 'ta.name', 'ta.account_type', 'ta.bank_name',
                'ta.account_name', 'ta.account_number', 'ta.is_active',
                'ta.finance_coa_id', 'legacy.code as legacy_coa_code',
                'legacy.account_type as legacy_type', 'legacy.is_active as legacy_active',
                'legacy.is_postable as legacy_postable', 'legacy.is_header as legacy_header',
            ]);
        $partial = $rows->count() > self::LIMIT;
        $accounts = [];
        $bankCount = 0;
        $activeBankCount = 0;
        $readyCount = 0;
        $blockedCount = 0;
        $cashCount = 0;
        foreach ($rows->take(self::LIMIT) as $row) {
            if ((string) $row->account_type !== 'BANK') {
                $cashCount++;
                continue;
            }
            $bankCount++;
            $active = (bool) $row->is_active;
            if ($active) $activeBankCount++;
            $problems = [];
            if (!$active) $problems[] = 'TREASURY_INACTIVE';
            $bankName = trim((string) ($row->bank_name ?? ''));
            $bankNumber = trim((string) ($row->account_number ?? ''));
            // The existing PO BankGate requires bank_name + number. An
            // account holder label is advisory until verified by real bank data.
            $warnings = trim((string) ($row->account_name ?? '')) === ''
                ? ['ACCOUNT_HOLDER_NAME_NOT_SET'] : [];
            if ($bankName === '') $problems[] = 'BANK_NAME_MISSING';
            if ($bankNumber === '') $problems[] = 'ACCOUNT_NUMBER_MISSING';
            if ((string) ($row->legacy_coa_code ?? '') === '') $problems[] = 'LEGACY_COA_MISSING';
            if ($row->legacy_active === null || !(bool) $row->legacy_active
                || !(bool) $row->legacy_postable || (bool) $row->legacy_header
                || (string) $row->legacy_type !== 'ASSET') {
                $problems[] = 'LEGACY_COA_NOT_POSTABLE_ASSET';
            }
            $codes = $bridgeByLegacy[(string) $row->finance_coa_id] ?? [];
            if (count($codes) === 0) $problems[] = 'APPROVED_CROSSWALK_MISSING';
            if (count($codes) > 1) $problems[] = 'MULTIPLE_APPROVED_CROSSWALKS';
            $canonical = count($codes) === 1 ? $codes[0] : null;
            if ($canonical !== null) {
                $mapped = $bankCatalogByCode[$canonical] ?? null;
                if ($mapped === null) $problems[] = 'CROSSWALK_NOT_BANK_COA_SAME_PT';
                elseif ((string) $mapped['treasury_mapping'] !== 'VERIFIED_BRIDGE'
                    || (int) $mapped['linked_treasury_count'] !== 1) {
                    $problems[] = 'TREASURY_COA_NOT_ONE_TO_ONE';
                }
            }
            if ($catalog['status'] !== 'READY') $problems[] = 'BANK_COA_CATALOG_NOT_READY';
            if (!$problems) $readyCount++; else $blockedCount++;

            // Never expose plaintext bank number, Treasury ULID, legacy ID,
            // full account holder name, or audit trail of sensitive identity.
            $digits = preg_replace('/\D/u', '', $bankNumber) ?? '';
            $accounts[] = [
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'bank_name' => $bankName,
                'account_masked' => $digits === '' ? null : '••••' . substr($digits, -4),
                'identity_complete' => $bankName !== '' && $bankNumber !== '',
                'active' => $active,
                'legacy_coa_code' => (string) ($row->legacy_coa_code ?? ''),
                'canonical_bank_coa_code' => $canonical,
                'approved_crosswalk_count' => count($codes),
                'status' => $problems ? 'BLOCKED' : 'PREFLIGHT_PASS',
                'blockers' => array_values(array_unique($problems)),
                'warnings' => $warnings,
            ];
        }

        $unmapped = count(array_filter($coaRows,
            static fn (array $row): bool => $row['status'] !== 'VERIFIED_BRIDGE'));
        return [
            'company_code' => $company,
            'status' => $partial ? 'PARTIAL_REVIEW_REQUIRED'
                : ($catalog['status'] !== 'READY' ? 'CATALOG_NOT_READY'
                    : ($blockedCount > 0 || $unmapped > 0 || $readyCount === 0 ? 'NEEDS_ATTENTION' : 'PREFLIGHT_PASS')),
            'catalog_status' => (string) $catalog['status'],
            'coa_source' => $master ?: null,
            'summary' => [
                'bank_coa_postable' => (int) ($catalog['active_bank_coa_count'] ?? 0),
                'bank_coa_verified' => (int) ($catalog['linked_bank_coa_count'] ?? 0),
                'bank_coa_unmapped_or_ambiguous' => $unmapped,
                'treasury_bank_total' => $bankCount,
                'treasury_bank_active' => $activeBankCount,
                'treasury_bank_preflight_pass' => $readyCount,
                'treasury_bank_blocked' => $blockedCount,
                'treasury_cash_in_list' => $cashCount,
            ],
            'bank_coas' => $coaRows,
            'treasury_accounts' => $accounts,
            'partial' => $partial,
            'message' => $partial
                ? 'Daftar Treasury melebihi batas 200; angka hanya untuk baris terbaca. Perlu audit administrator.'
                : 'Preflight informasional, bukan persetujuan dana atau izin release. Gate server I12 tetap final.',
            'database_writes' => 0,
        ];
    }

    private function unavailable(string $company, string $reason): array
    {
        return [
            'company_code' => $company, 'status' => $reason,
            'message' => 'Master Treasury Finance belum siap; periksa konfigurasi oleh administrator.',
            'summary' => null, 'bank_coas' => [], 'treasury_accounts' => [],
            'partial' => false, 'database_writes' => 0,
        ];
    }
}
