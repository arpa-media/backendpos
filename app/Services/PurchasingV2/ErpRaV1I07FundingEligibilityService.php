<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ERP-RA-V1-I07: bulk/read-only projection of the SAME BANK invariants
 * enforced by FundRequestV2I12BankGateService at the real write boundary.
 * Never returns a full account number, creates a bridge, or grants rights.
 */
final class ErpRaV1I07FundingEligibilityService
{
    private const LIMIT = 150;

    /**
     * @return array{accounts:array,summary:array}
     */
    public function forCompany(string $company, array $catalog): array
    {
        $company = strtoupper(trim($company));
        $empty = [
            'accounts' => [],
            'summary' => ['company_code' => $company, 'status' => 'MASTER_UNAVAILABLE',
                'eligible_count' => null, 'blocked_count' => null,
                'partial' => false, 'database_writes' => 0],
        ];
        if (!Schema::hasTable('finance_treasury_accounts')
            || !Schema::hasTable('finance_chart_of_accounts')) return $empty;

        $rows = DB::table('finance_treasury_accounts as ta')
            ->leftJoin('finance_chart_of_accounts as legacy', 'legacy.id', '=', 'ta.finance_coa_id')
            ->where('ta.company_code', $company)->where('ta.account_type', 'BANK')
            ->orderBy('ta.code')->limit(self::LIMIT + 1)
            ->get([
                'ta.id', 'ta.company_code', 'ta.code', 'ta.name', 'ta.bank_name',
                'ta.account_number', 'ta.finance_coa_id', 'ta.is_active',
                'legacy.code as legacy_code', 'legacy.is_active as legacy_active',
                'legacy.is_postable as legacy_postable', 'legacy.is_header as legacy_header',
                'legacy.account_type as legacy_type',
            ]);
        $partial = $rows->count() > self::LIMIT;
        $accounts = $rows->take(self::LIMIT);
        $legacyIds = $accounts->pluck('finance_coa_id')->filter()->unique()->values()->all();
        $source = (string) ($catalog['source'] ?? '');
        $codesByLegacy = [];
        if ($company !== 'APB' && ($catalog['status'] ?? '') === 'READY' && $legacyIds) {
            if ($source === 'finance_v1_i03_company_coas'
                && Schema::hasTable('finance_v1_i06_canonical_gl_crosswalks')) {
                $matches = DB::table('finance_v1_i06_canonical_gl_crosswalks as bridge')
                    ->join('finance_v1_i03_company_coas as canonical',
                        'canonical.id', '=', 'bridge.canonical_coa_id')
                    ->where('bridge.company_code', $company)
                    ->where('canonical.company_code', $company)
                    ->where('bridge.status', 'APPROVED')->where('bridge.is_active', true)
                    ->where('canonical.is_active', true)->where('canonical.is_postable', true)
                    ->where('canonical.is_header', false)
                    ->whereIn('bridge.legacy_coa_id', $legacyIds)
                    ->get(['bridge.legacy_coa_id', 'canonical.id', 'canonical.code']);
            } elseif ($source === 'finance_v11_company_coas'
                && Schema::hasTable('finance_v11_i10_coa_gl_bridges')) {
                $matches = DB::table('finance_v11_i10_coa_gl_bridges as bridge')
                    ->join('finance_v11_company_coas as canonical',
                        'canonical.id', '=', 'bridge.v11_coa_id')
                    ->where('bridge.company_code', $company)
                    ->where('canonical.company_code', $company)
                    ->where('bridge.is_active', true)
                    ->where('canonical.is_active', true)->where('canonical.is_postable', true)
                    ->where('canonical.is_header', false)
                    ->whereIn('bridge.legacy_coa_id', $legacyIds)
                    ->get(['bridge.legacy_coa_id', 'canonical.id', 'canonical.code']);
            } else {
                $matches = collect();
            }
            foreach ($matches as $row) {
                $codesByLegacy[(string) $row->legacy_coa_id][] = [
                    'id' => (string) $row->id, 'code' => (string) $row->code,
                ];
            }
        }
        $catalogByCode = [];
        foreach ((array) ($catalog['items'] ?? []) as $item) {
            $catalogByCode[(string) $item['code']][] = $item;
        }

        $out = [];
        $eligibleCount = 0;
        foreach ($accounts as $row) {
            $reason = null;
            $canonical = null;
            $verified = false;
            if (!(bool) $row->is_active) {
                $reason = 'Rekening Treasury BANK tidak aktif.';
            } elseif ($company !== 'APB'
                && (trim((string) $row->bank_name) === '' || trim((string) $row->account_number) === '')) {
                $reason = 'Identitas bank atau nomor rekening sumber belum lengkap.';
            } elseif (!$row->legacy_code || !(bool) $row->legacy_active
                || !(bool) $row->legacy_postable || (bool) $row->legacy_header
                || ($company !== 'APB' && (string) $row->legacy_type !== 'ASSET')) {
                $reason = 'CoA legacy sumber tidak aktif/postable/ASSET leaf.';
            } elseif ($company === 'APB') {
                // I12 explicitly preserves older Warehouse/APB ledger flow.
                $verified = true;
            } elseif (($catalog['status'] ?? '') !== 'READY') {
                $reason = 'Katalog CoA BANK PT belum siap; hubungi Master Data Finance.';
            } else {
                $bridges = $codesByLegacy[(string) $row->finance_coa_id] ?? [];
                if (count($bridges) !== 1) {
                    $reason = count($bridges) === 0
                        ? 'Perlu Mapping Treasury: approved crosswalk ke CoA BANK PT belum ada.'
                        : 'Crosswalk approved ambigu; perlu audit Finance.';
                } else {
                    $canonical = $bridges[0];
                    $candidates = $catalogByCode[$canonical['code']] ?? [];
                    if (count($candidates) !== 1
                        || (string) $candidates[0]['treasury_mapping'] !== 'VERIFIED_BRIDGE'
                        || (int) $candidates[0]['linked_treasury_count'] !== 1) {
                        $reason = 'Perlu Mapping Treasury: CoA BANK PT harus tepat satu rekening Treasury aktif.';
                    } else {
                        $verified = true;
                    }
                }
            }
            if ($partial) {
                $verified = false;
                $reason = 'Jumlah rekening Treasury melebihi batas audit 150; perlu pemeriksaan administrator.';
            }
            if ($verified) $eligibleCount++;
            $digits = preg_replace('/\D/u', '', (string) ($row->account_number ?? '')) ?? '';
            $out[] = [
                'id' => (string) $row->id, 'company_code' => (string) $row->company_code,
                'code' => (string) $row->code, 'name' => (string) $row->name,
                'bank_name' => (string) ($row->bank_name ?? ''),
                'account_masked' => $digits === '' ? '' : '••••' . substr($digits, -4),
                'finance_coa_code' => (string) ($row->legacy_code ?? ''),
                'canonical_bank_coa_code' => (string) ($canonical['code'] ?? ''),
                'canonical_bank_coa_id' => (string) ($canonical['id'] ?? ''),
                'funding_eligible' => $verified,
                'funding_mapping_status' => $verified
                    ? ($company === 'APB' ? 'APB_LEGACY_WAREHOUSE' : 'VERIFIED_BRIDGE')
                    : 'BLOCKED',
                'funding_blocker' => $reason,
            ];
        }
        return [
            'accounts' => $out,
            'summary' => [
                'company_code' => $company,
                'status' => $partial ? 'PARTIAL_SAFE_STOP' : 'READY',
                'eligible_count' => $eligibleCount,
                'blocked_count' => count($out) - $eligibleCount,
                'partial' => $partial, 'database_writes' => 0,
            ],
        ];
    }
}
