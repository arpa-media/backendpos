<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PurchasingV2\FundRequestV2I11BankCoaCatalogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Read-only and PT-scoped: never reveal account numbers, ULIDs, or credentials. */
final class ErpFixPrI11Hf01BankMappingAuditCommand extends Command
{
    protected $signature = 'erp-fix-pr:i11-hf01-bank-mapping-audit {--company=BKJB : BKJB atau MDMF}';
    protected $description = 'I11-HF01 audit crosswalk kanonik -> legacy -> Treasury BANK per PT; read-only.';

    public function handle(FundRequestV2I11BankCoaCatalogService $catalog): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        if (!in_array($company, ['BKJB', 'MDMF'], true)) {
            $this->error('Gunakan --company=BKJB atau --company=MDMF.');
            return self::FAILURE;
        }
        try {
            $listing = $catalog->forCompany($company);
            if ($listing['status'] !== 'READY') {
                $this->line(json_encode([
                    'contract' => 'ERP-FIX-PR-I11-HF01', 'mode' => 'READ_ONLY',
                    'company_code' => $company, 'status' => $listing['status'],
                    'database_writes' => 0,
                ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
                return self::FAILURE;
            }

            $required = ['finance_treasury_accounts', 'finance_chart_of_accounts'];
            $master = (string) $listing['source'];
            if ($master === 'finance_v1_i03_company_coas') {
                $required[] = 'finance_v1_i06_canonical_gl_crosswalks';
            } elseif ($master === 'finance_v11_company_coas') {
                $required[] = 'finance_v11_i10_coa_gl_bridges';
            } else {
                throw new \RuntimeException('COA master unsupported; audit safe-stop.');
            }
            $missing = array_values(array_filter($required,
                static fn (string $name): bool => !Schema::hasTable($name)));
            if ($missing) {
                $this->line(json_encode([
                    'contract' => 'ERP-FIX-PR-I11-HF01', 'mode' => 'READ_ONLY',
                    'company_code' => $company, 'status' => 'MAPPING_SCHEMA_MISSING',
                    'coa_source' => $master, 'missing_tables' => $missing,
                    'database_writes' => 0,
                ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
                return self::FAILURE;
            }

            $treasury = DB::table('finance_treasury_accounts as t')
                ->leftJoin('finance_chart_of_accounts as l', 'l.id', '=', 't.finance_coa_id')
                ->where('t.company_code', $company)->where('t.account_type', 'BANK')
                ->get(['t.code', 't.finance_coa_id', 't.is_active',
                    'l.is_active as coa_active', 'l.is_postable as coa_postable',
                    'l.is_header as coa_header', 'l.account_type as coa_type']);
            $treasuryByLegacy = [];
            $activeTreasury = 0;
            $genericTreasury = 0;
            foreach ($treasury as $account) {
                if (strtoupper((string) $account->code) === 'BANK') $genericTreasury++;
                $valid = (bool) $account->is_active && (bool) $account->coa_active
                    && (bool) $account->coa_postable && !(bool) $account->coa_header
                    && strtoupper((string) $account->coa_type) === 'ASSET';
                if (!$valid) continue;
                $activeTreasury++;
                $id = (string) $account->finance_coa_id;
                $treasuryByLegacy[$id] = ($treasuryByLegacy[$id] ?? 0) + 1;
            }

            if ($master === 'finance_v1_i03_company_coas') {
                $bridges = DB::table('finance_v1_i06_canonical_gl_crosswalks as x')
                    ->join('finance_v1_i03_company_coas as c', 'c.id', '=', 'x.canonical_coa_id')
                    ->where('x.company_code', $company)->where('c.company_code', $company)
                    ->get(['c.id as canonical_id', 'x.legacy_coa_id', 'x.is_active', 'x.status']);
            } else {
                $bridges = DB::table('finance_v11_i10_coa_gl_bridges as x')
                    ->join('finance_v11_company_coas as c', 'c.id', '=', 'x.v11_coa_id')
                    ->where('x.company_code', $company)->where('c.company_code', $company)
                    ->get(['c.id as canonical_id', 'x.legacy_coa_id', 'x.is_active']);
            }
            $crosswalkByCoa = [];
            foreach ($bridges as $bridge) {
                $crosswalkByCoa[(string) $bridge->canonical_id] = $bridge;
            }

            $counts = [
                'READY' => 0,
                'NO_CROSSWALK' => 0,
                'CROSSWALK_NOT_APPROVED' => 0,
                'TREASURY_NOT_REGISTERED' => 0,
                'MULTIPLE_TREASURY' => 0,
            ];
            $samples = [];
            foreach ($listing['items'] as $coa) {
                $bridge = $crosswalkByCoa[(string) $coa['id']] ?? null;
                if (!$bridge) {
                    $reason = 'NO_CROSSWALK';
                } elseif (!(bool) $bridge->is_active || ($master === 'finance_v1_i03_company_coas'
                    && strtoupper((string) $bridge->status) !== 'APPROVED')) {
                    $reason = 'CROSSWALK_NOT_APPROVED';
                } else {
                    $qty = (int) ($treasuryByLegacy[(string) $bridge->legacy_coa_id] ?? 0);
                    $reason = $qty === 1 ? 'READY' : ($qty > 1 ? 'MULTIPLE_TREASURY' : 'TREASURY_NOT_REGISTERED');
                }
                $counts[$reason]++;
                // Only report source COA codes: never include bank numbers or ULIDs.
                if ($reason !== 'READY' && count($samples) < 12) {
                    $samples[] = ['coa_code' => (string) $coa['code'], 'reason' => $reason];
                }
            }
            if ($counts['READY'] !== (int) $listing['linked_bank_coa_count']) {
                throw new \RuntimeException('CATALOG_AUDIT_MISMATCH; jangan melakukan mapping sampai diverifikasi.');
            }

            $this->line(json_encode([
                'contract' => 'ERP-FIX-PR-I11-HF01', 'mode' => 'READ_ONLY',
                'company_code' => $company, 'status' => 'READY',
                'coa_source' => $master,
                'required_policy' => 'ONE_APPROVED_CROSSWALK_AND_ONE_ACTIVE_TREASURY_BANK_PER_COA_SAME_PT',
                'active_bank_coa_count' => count($listing['items']),
                'verified_bank_coa_count' => $counts['READY'],
                'treasury_bank_rows' => $treasury->count(),
                'eligible_treasury_bank_rows' => $activeTreasury,
                'generic_bank_treasury_rows' => $genericTreasury,
                'mapping_reasons' => $counts,
                'sample_unmapped_codes' => $samples,
                'database_writes' => 0,
                'next_step' => 'Finance Admin verifikasi satu rekening Treasury BANK aktif per COA, beserta approved crosswalk yang sesuai master PT. Tidak ada auto-mapping atau auto-grant.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('SAFE_STOP READ_ONLY: '.$error->getMessage());
            return self::FAILURE;
        }
    }
}
