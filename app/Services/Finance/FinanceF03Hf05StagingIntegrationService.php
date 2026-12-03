<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Executable READ-ONLY integration of HF02/HF03/HF04 in a staging CLI.
 * This class does not register itself as an active GP or I11-I18 callback.
 * Never substitute a PT journal ID into a legacy journal foreign key.
 */
final class FinanceF03Hf05StagingIntegrationService
{
    private const MODULES = ['I11','I12','I13','I14','I15','I16','I17','I18'];

    public function assertStagingDatabase(string $expectedDatabase): array
    {
        $actual = (string) DB::connection()->getDatabaseName();
        $environment = (string) app()->environment();
        if (!in_array($environment, ['local','testing','staging'], true)
            || !preg_match('/^[a-zA-Z0-9_]+$/D', $actual)
            || !preg_match('/(?:_staging|_stage|_test|_testing|_uat)$/iD', $actual)
            || $expectedDatabase === '' || !hash_equals($actual, $expectedDatabase)) {
            throw new LogicException('STAGING_ONLY: APP_ENV non-production dan database terpisah *_staging/*_test/*_uat wajib; nama database harus cocok --expected-db.');
        }
        return ['app_environment' => $environment, 'database_name' => $actual, 'isolated_staging_database' => true];
    }

    /** Exercise BOTH real HF04 callback entrypoints in negative mode. No SQL mutation possible. */
    public function lockedCallbackProof(string $company, string $gpId): array
    {
        $bridge = app(FinanceF03Hf04PtCallbackBridge::class);
        $proof = [];
        foreach (['afterPtPost','afterPtReversal'] as $method) {
            $blocked = false;
            try {
                $bridge->{$method}($company, $gpId, $gpId);
            } catch (LogicException $error) {
                $blocked = str_contains($error->getMessage(), 'single-writer production cutover is not authorized');
            }
            $proof[$method.'_locked'] = $blocked;
            if (!$blocked) throw new LogicException('PT callback unexpectedly bypassed single-writer gate: '.$method);
        }
        return $proof;
    }

    /** Validate one existing GP; expected DRAFT, POSTED or REVERSED (DRAFT with a PT reversal). */
    public function inspectPosting(string $company, string $gpId, string $expected): array
    {
        $expected = strtoupper($expected);
        if (!in_array($expected, ['DRAFT','POSTED','REVERSED'], true)) {
            throw new InvalidArgumentException('Expected GP stage tidak valid.');
        }
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $gpId)) {
            throw new InvalidArgumentException('ID GP harus ULID.');
        }
        $gp = DB::table('finance_general_postings')->where('company_code', $company)->where('id', $gpId)
            ->first(['id','company_code','outlet_id','status','posting_version','journal_date','business_date']);
        if (!$gp) throw new InvalidArgumentException('GP tidak ada pada PT yang dipilih.');
        $identity = app(FinanceF03Hf02JournalReferenceAdapter::class)->inspect($company, $gpId);
        $domain = app(FinanceF03Hf03PtDomainJournalAdapter::class)->inspect($company, $gpId);
        $callback = app(FinanceF03Hf04PtCallbackBridge::class)->preview($company, $gpId);
        $issues = array_merge($identity['issues'], $domain['findings'], $callback['findings']);
        $version = (int) $gp->posting_version;
        $references = array_values(array_filter($identity['references'], static fn (array $row) =>
            $row['posting_version'] === $version));
        $pt = array_values(array_filter($references, static fn (array $row) =>
            $row['ledger_system'] === FinanceF03Hf02JournalReferenceAdapter::PT));
        $domainLinks = array_values(array_filter($domain['typed_pt_domain_references'], static fn (array $row) =>
            $row['posting_version'] === $version));
        $sources = $domain['domain_sources'];
        $lineParity = null;
        $reversalParity = null;
        if ($expected === 'DRAFT') {
            if ($gp->status !== 'DRAFT' || $version !== 0 || $references !== [] || $domainLinks !== []) {
                $issues[] = 'DRAFT_NOT_UNPOSTED_ZERO_VERSION';
            }
        } elseif ($expected === 'POSTED') {
            if ($gp->status !== 'POSTED' || $version < 1 || count($pt) !== 1
                || count($references) !== 1 || !$pt[0]['safe_for_pt_fk']
                || $pt[0]['journal_status'] !== 'POSTED') $issues[] = 'POSTED_GP_PT_IDENTITY_INVALID';
            if (count($sources) !== 1 || count($domainLinks) !== 1
                || ($domainLinks[0]['status'] ?? null) !== 'POSTED'
                || !($domainLinks[0]['pt_fk_and_lineage_verified'] ?? false)) {
                $issues[] = 'POSTED_DOMAIN_CALLBACK_LINK_MISSING_OR_INVALID';
            }
            if (count($pt) === 1) $lineParity = $this->journalParity($company, $pt[0]['journal_entry_id']);
        } else {
            if ($gp->status !== 'DRAFT' || $version < 1 || count($pt) !== 1
                || count($references) !== 1 || !$pt[0]['safe_for_pt_fk']) {
                $issues[] = 'REVERSED_GP_PT_IDENTITY_INVALID';
            }
            if (count($sources) !== 1 || count($domainLinks) !== 1
                || ($domainLinks[0]['status'] ?? null) !== 'REVERSED'
                || empty($domainLinks[0]['pt_reversal_journal_id'])
                || !($domainLinks[0]['pt_fk_and_lineage_verified'] ?? false)) {
                $issues[] = 'REVERSED_DOMAIN_CALLBACK_LINK_MISSING_OR_INVALID';
            }
            if (count($pt) === 1 && count($domainLinks) === 1 && !empty($domainLinks[0]['pt_reversal_journal_id'])) {
                $lineParity = $this->journalParity($company, $pt[0]['journal_entry_id']);
                $reversalParity = $this->reversalParity($company, $pt[0]['journal_entry_id'],
                    (string) $domainLinks[0]['pt_reversal_journal_id']);
            }
        }
        if ($lineParity && $lineParity['findings'] !== []) $issues = array_merge($issues, $lineParity['findings']);
        if ($reversalParity && $reversalParity['findings'] !== []) $issues = array_merge($issues, $reversalParity['findings']);
        $period = app(PtJournalPeriodEvidenceService::class)->inspect(
            $company, (string) $gp->business_date, (string) $gp->journal_date);
        if ($expected !== 'DRAFT' && !$period['i06_periods_all_explicit_open']) {
            $issues[] = 'PERIOD_EVIDENCE_INCOMPLETE_OR_LOCKED';
        }
        return [
            'gp_id' => $gpId, 'expected_stage' => $expected,
            'actual_gp_status' => (string) $gp->status, 'version' => $version,
            'company_code' => $company, 'outlet_id' => $gp->outlet_id,
            'source_module' => count($sources) === 1 ? $sources[0]['module'] : null,
            'domain_source_count' => count($sources), 'pt_reference_count' => count($pt),
            'legacy_references_current_version' => count($references) - count($pt),
            'domain_sidecar_count' => count($domainLinks), 'line_parity' => $lineParity,
            'reversal_parity' => $reversalParity, 'period_evidence' => $period,
            'findings' => array_values(array_unique($issues)), 'database_writes' => 0,
        ];
    }

    /** Validate every line against a company CoA; net debit == credit and the header. */
    public function journalParity(string $company, string $journalId): array
    {
        if (!Schema::hasTable('finance_pt_journal_lines') || !Schema::hasTable('finance_v11_company_coas')) {
            throw new LogicException('PT journal/CoA table tidak tersedia.');
        }
        $journal = DB::table('finance_pt_journal_entries')->where('company_code', $company)
            ->where('id', $journalId)->first(['id','status','total_debit','total_credit']);
        if (!$journal) throw new LogicException('PT journal tidak ditemukan.');
        $rows = DB::table('finance_pt_journal_lines as l')
            ->leftJoin('finance_v11_company_coas as c', function ($join): void {
                $join->on('c.id', '=', 'l.company_coa_id')->on('c.company_code', '=', 'l.company_code');
            })
            ->where('l.company_code', $company)->where('l.journal_entry_id', $journalId)
            ->orderBy('l.line_no')->limit(101)
            ->get(['l.line_no','l.company_coa_id','l.debit','l.credit','c.id as coa_id','c.is_postable','c.is_header']);
        $issues = []; $debit = 0; $credit = 0;
        foreach ($rows as $index => $line) {
            $d = PtJournalDraftPlanner::decimalToCents((string) $line->debit);
            $c = PtJournalDraftPlanner::decimalToCents((string) $line->credit);
            if ((int) $line->line_no !== $index + 1 || !$line->coa_id
                || !$line->is_postable || $line->is_header || ($d > 0 && $c > 0) || ($d === 0 && $c === 0)) {
                $issues[] = 'PT_LINE_ACCOUNT_SEQUENCE_OR_SIDE_INVALID';
            }
            $debit += $d; $credit += $c;
        }
        if ($rows->count() < 2 || $rows->count() > 100 || $debit <= 0 || $credit !== $debit
            || PtJournalDraftPlanner::centsToDecimal($debit) !== (string) $journal->total_debit
            || PtJournalDraftPlanner::centsToDecimal($credit) !== (string) $journal->total_credit) {
            $issues[] = 'PT_LEDGER_LINE_HEADER_NOT_BALANCED';
        }
        return ['journal_entry_id' => $journalId, 'status' => (string) $journal->status,
            'line_count' => $rows->count(), 'debit' => PtJournalDraftPlanner::centsToDecimal($debit),
            'credit' => PtJournalDraftPlanner::centsToDecimal($credit),
            'findings' => array_values(array_unique($issues))];
    }

    private function reversalParity(string $company, string $originalId, string $reversalId): array
    {
        $original = DB::table('finance_pt_journal_entries')->where('company_code', $company)
            ->where('id', $originalId)->first(['id','reversal_journal_id','total_debit','total_credit']);
        $reversed = DB::table('finance_pt_journal_entries')->where('company_code', $company)
            ->where('id', $reversalId)->first(['id','reversal_of_journal_id','status','total_debit','total_credit']);
        $issues = [];
        if (!$original || !$reversed || $original->reversal_journal_id !== $reversalId
            || $reversed->reversal_of_journal_id !== $originalId || $reversed->status !== 'POSTED') {
            $issues[] = 'REVERSAL_EXACT_PT_IDENTITY_MISMATCH';
        }
        if ($original && $reversed && ((string) $original->total_debit !== (string) $reversed->total_credit
            || (string) $original->total_credit !== (string) $reversed->total_debit)) {
            $issues[] = 'REVERSAL_TOTALS_NOT_SWAPPED';
        }
        $debits = []; $credits = [];
        foreach ([$originalId, $reversalId] as $idx => $journalId) {
            $lines = DB::table('finance_pt_journal_lines')->where('company_code', $company)
                ->where('journal_entry_id', $journalId)->limit(101)
                ->get(['company_coa_id','debit','credit']);
            if ($lines->count() < 2 || $lines->count() > 100) $issues[] = 'REVERSAL_LINE_COUNT_INVALID';
            foreach ($lines as $line) {
                $key = (string) $line->company_coa_id;
                $debits[$idx][$key] = ($debits[$idx][$key] ?? 0)
                    + PtJournalDraftPlanner::decimalToCents((string) $line->debit);
                $credits[$idx][$key] = ($credits[$idx][$key] ?? 0)
                    + PtJournalDraftPlanner::decimalToCents((string) $line->credit);
            }
        }
        $keys = array_unique(array_merge(array_keys($debits[0] ?? []), array_keys($debits[1] ?? []),
            array_keys($credits[0] ?? []), array_keys($credits[1] ?? [])));
        foreach ($keys as $key) {
            if (($debits[0][$key] ?? 0) !== ($credits[1][$key] ?? 0)
                || ($credits[0][$key] ?? 0) !== ($debits[1][$key] ?? 0)) {
                $issues[] = 'REVERSAL_COA_LINE_NOT_EXACT_OPPOSITE';
                break;
            }
        }
        return ['original_journal_entry_id' => $originalId, 'reversal_journal_entry_id' => $reversalId,
            'findings' => array_values(array_unique($issues))];
    }

    /** I12 & I17 integration: invoke real HF04 PT-only readers with no fallback. */
    public function readerProof(string $company, string $outletId, string $i11LinkId): array
    {
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $outletId)
            || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $i11LinkId)) {
            throw new InvalidArgumentException('Outlet atau I11 link bukan ULID.');
        }
        $readers = app(FinanceF03Hf04PtLedgerConsumerService::class);
        $sources = $readers->settlementSources($company, [$outletId]);
        $issues = [];
        $selected = [];
        foreach ($sources as $source) {
            // HF05 validates r.status and l.reconciliation_version omitted by HF04 candidate query.
            $row = DB::table('finance_reconciliations as r')
                ->join('finance_v11_i11_sales_recon_links as l', 'l.reconciliation_id', '=', 'r.id')
                ->where('l.id', $source['i11_link_id'])
                ->where('r.id', $source['reconciliation_id'])
                ->where('r.company_code', $company)->where('r.outlet_id', $outletId)
                ->first(['r.status','r.posting_version','l.reconciliation_version']);
            if (!$row || (string) $row->status !== 'POSTED'
                || (int) $row->posting_version !== (int) $row->reconciliation_version) {
                $issues[] = 'I12_RECONCILIATION_VERSION_OR_STATUS_MISMATCH';
            }
            if ((string) $source['company_code'] !== $company || (string) $source['outlet_id'] !== $outletId) {
                $issues[] = 'I12_CROSS_PT_OR_OUTLET_SOURCE';
            }
            if ((string) $source['i11_link_id'] === $i11LinkId) $selected[] = $source['allocation_id'];
        }
        $revenue = $readers->reclassRevenue($company, $i11LinkId);
        if ($revenue['ledger_system'] !== FinanceF03Hf02JournalReferenceAdapter::PT
            || PtJournalDraftPlanner::decimalToCents($revenue['revenue']) <= 0) {
            $issues[] = 'I17_PT_REVENUE_NOT_POSITIVE_OR_WRONG_LEDGER';
        }
        if ($selected === []) $issues[] = 'I12_I11_POSTED_SOURCE_NOT_IN_SETTLEMENT_CANDIDATES';
        return ['i12_source_count' => count($sources), 'i12_selected_allocation_count' => count($selected),
            'i17_pt_revenue' => $revenue, 'findings' => array_values(array_unique($issues)),
            'database_writes' => 0];
    }

    public static function allModules(): array { return self::MODULES; }
}
