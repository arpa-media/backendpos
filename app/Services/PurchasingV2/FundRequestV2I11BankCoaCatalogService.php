<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * I11 read-only BANK COA catalog per PT. Never creates a Treasury account,
 * rewrites a COA bridge, changes Spatie rights, or approves a payment.
 *
 * A company COA is NOT a transferable bank account. Transfer/reviewer actions
 * retain the legacy Treasury ULID and server-side verifiedAccount() guard.
 */
final class FundRequestV2I11BankCoaCatalogService
{
    private const MASTERS = ['finance_v1_i03_company_coas', 'finance_v11_company_coas'];
    private const LIMIT = 2500;

    public function forCompany(string $company): array
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
            return $this->emptyResult($company, 'INVALID_PT');
        }

        $master = null;
        $rows = null;
        // ERP_RA_V1_I18C_BANK_PT_CUTOVER: BKJB/MDMF always use V11; never silently fall back to V1.
        $priority = $company === 'APB' ? self::MASTERS : ['finance_v11_company_coas'];
        foreach ($priority as $table) {
            if (!Schema::hasTable($table)) continue;
            foreach (['id', 'company_code', 'code', 'name', 'parent_account_id', 'account_type',
                'account_group', 'sub_group', 'detail_account', 'is_active', 'is_postable', 'is_header'] as $column) {
                if (!Schema::hasColumn($table, $column)) {
                    return $this->emptyResult($company, 'MASTER_SCHEMA_INCOMPLETE');
                }
            }
            $records = DB::table($table)->where('company_code', $company)
                ->orderBy('code')->limit(self::LIMIT + 1)->get([
                    'id', 'company_code', 'code', 'name', 'parent_account_id', 'account_type',
                    'account_group', 'sub_group', 'detail_account', 'is_active', 'is_postable', 'is_header',
                ]);
            if ($records->count() > self::LIMIT) {
                return $this->emptyResult($company, 'MASTER_SIZE_REVIEW_REQUIRED');
            }
            if ($records->isNotEmpty()) {
                $master = $table;
                $rows = $records;
                break;
            }
        }
        if (!$master || $rows === null) return $this->emptyResult($company, 'MASTER_NOT_AVAILABLE');

        $nodes = [];
        foreach ($rows as $row) $nodes[(string) $row->id] = $row;
        $mapped = $this->verifiedTreasuryMap($company, $master);
        $items = [];
        $inactiveBank = 0;
        foreach ($rows as $row) {
            if (strtoupper((string) $row->account_type) !== 'ASSET'
                || !$this->isBankBranch($row, $nodes)) continue;
            if (!(bool) $row->is_active || !(bool) $row->is_postable || (bool) $row->is_header) {
                $inactiveBank++;
                continue;
            }
            $code = (string) $row->code;
            $items[] = [
                'id' => (string) $row->id,
                'company_code' => (string) $row->company_code,
                'code' => $code,
                'name' => (string) $row->name,
                'treasury_mapping' => (int) ($mapped[$code] ?? 0) === 1 ? 'VERIFIED_BRIDGE' : 'NEEDS_MAPPING',
                'linked_treasury_count' => (int) ($mapped[$code] ?? 0),
                // IDs for the source bank accounts are purposefully not included here.
                // Only funding_accounts from the existing reviewer flow are actionable.
                'selectable' => false,
            ];
        }
        return [
            'company_code' => $company,
            'status' => $items ? 'READY' : 'NO_BANK_CANDIDATES',
            'source' => $master,
            'items' => $items,
            'active_bank_coa_count' => count($items),
            'linked_bank_coa_count' => count(array_filter($items,
                static fn (array $item): bool => $item['treasury_mapping'] === 'VERIFIED_BRIDGE')),
            'inactive_or_header_bank_count' => $inactiveBank,
            'database_writes' => 0,
        ];
    }

    private function emptyResult(string $company, string $status): array
    {
        return ['company_code' => $company, 'status' => $status, 'source' => null,
            'items' => [], 'active_bank_coa_count' => 0, 'linked_bank_coa_count' => 0,
            'inactive_or_header_bank_count' => 0, 'database_writes' => 0];
    }

    /** Recognize a BANK leaf by itself or an explicit BANK ancestor, not by asset type alone. */
    private function isBankBranch(object $row, array $nodes): bool
    {
        // HF01: clearing/ayat-silang accounts are not cash available for transfer,
        // even when an ancestor contains the word BANK.
        if (preg_match('/\b(?:AYAT\s+SILANG|CLEARING|KLIRING|REKENING\s+ANTARA|TRANSIT)\b/u',
            strtoupper(trim((string) $row->name)))) return false;
        $visited = [];
        $current = $row;
        for ($depth = 0; $depth < 16 && $current; $depth++) {
            $id = (string) $current->id;
            if (isset($visited[$id])) break;
            $visited[$id] = true;
            if ($this->bankSignal($current)) return true;
            $parent = (string) ($current->parent_account_id ?? '');
            $current = $parent !== '' ? ($nodes[$parent] ?? null) : null;
        }
        return false;
    }

    private function bankSignal(object $row): bool
    {
        $name = strtoupper(trim((string) $row->name));
        // Shared "Kas dan Bank" heading must not classify cash-only descendants.
        if (preg_match('/\bKAS\b\s*(?:DAN|&|\/)\s*\bBANK\b/u', $name)) return false;
        if (preg_match('/\b(?:BANK|BCA|BRI|BNI|MANDIRI|CIMB|PERMATA|OCBC|DANAMON|PANIN|MAYBANK|BTPN|BPR|BPD)\b/u', $name)) {
            return true;
        }
        $sub = strtoupper(trim((string) ($row->sub_group ?? '')));
        $detail = strtoupper(trim((string) ($row->detail_account ?? '')));
        $group = strtoupper(trim((string) ($row->account_group ?? '')));
        return $sub === 'BANK' || $detail === 'BANK' || $group === 'BANK';
    }

    /**
     * HF01: use the approved crosswalk belonging to the ACTUAL COA master.
     * V1 canonical and V11 are separate masters. Same-looking codes do not
     * authorize an implicit V1->V11 bridge. One PT COA needs exactly one
     * active Treasury BANK row; 0 or >1 is never a verified funding source.
     */
    private function verifiedTreasuryMap(string $company, string $master): array
    {
        foreach (['finance_treasury_accounts', 'finance_chart_of_accounts'] as $table) {
            if (!Schema::hasTable($table)) return [];
        }
        $treasury = DB::table('finance_treasury_accounts as ta')
            ->join('finance_chart_of_accounts as legacy', 'legacy.id', '=', 'ta.finance_coa_id')
            ->where('ta.company_code', $company)->where('ta.is_active', true)
            ->where('ta.account_type', 'BANK')->where('legacy.is_active', true)
            ->where('legacy.is_postable', true)->where('legacy.is_header', false)
            ->where('legacy.account_type', 'ASSET')
            ->get(['ta.finance_coa_id']);
        $byLegacy = [];
        foreach ($treasury as $account) {
            $id = (string) $account->finance_coa_id;
            $byLegacy[$id] = ($byLegacy[$id] ?? 0) + 1;
        }
        if (!$byLegacy) return [];

        if ($master === 'finance_v1_i03_company_coas') {
            if (!Schema::hasTable('finance_v1_i06_canonical_gl_crosswalks')) return [];
            $bridges = DB::table('finance_v1_i06_canonical_gl_crosswalks as bridge')
                ->join('finance_v1_i03_company_coas as canonical',
                    'canonical.id', '=', 'bridge.canonical_coa_id')
                ->where('bridge.company_code', $company)
                ->where('canonical.company_code', $company)
                ->where('bridge.status', 'APPROVED')->where('bridge.is_active', true)
                ->where('canonical.is_active', true)->where('canonical.is_postable', true)
                ->where('canonical.is_header', false)
                ->get(['canonical.code', 'bridge.legacy_coa_id']);
        } elseif ($master === 'finance_v11_company_coas') {
            if (!Schema::hasTable('finance_v11_i10_coa_gl_bridges')) return [];
            $bridges = DB::table('finance_v11_i10_coa_gl_bridges as bridge')
                ->join('finance_v11_company_coas as canonical',
                    'canonical.id', '=', 'bridge.v11_coa_id')
                ->where('bridge.company_code', $company)
                ->where('canonical.company_code', $company)
                ->where('bridge.is_active', true)
                ->where('canonical.is_active', true)->where('canonical.is_postable', true)
                ->where('canonical.is_header', false)
                ->get(['canonical.code', 'bridge.legacy_coa_id']);
        } else {
            return [];
        }

        $result = [];
        foreach ($bridges as $bridge) {
            $count = (int) ($byLegacy[(string) $bridge->legacy_coa_id] ?? 0);
            if ($count) $result[(string) $bridge->code] = ($result[(string) $bridge->code] ?? 0) + $count;
        }
        return $result;
    }
}
