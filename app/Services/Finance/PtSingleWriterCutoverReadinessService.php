<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Cutover design review only. No writer binding, journal insert, or approval.
 * A review result MUST NOT be interpreted as permission to post to PT journals.
 */
final class PtSingleWriterCutoverReadinessService
{
    private const EXPECTED = [
        'BKJB' => ['all' => 523, 'postable' => 410],
        'MDMF' => ['all' => 475, 'postable' => 362],
        'APB' => ['all' => 415, 'postable' => 302],
    ];

    private const SOURCE_HASHES = [
        'journal_writer' => ['app/Services/Finance/FinanceJournalService.php', '7d25fb117c062df6a8cb276bbd603cb0fb2c33db4ec8c9efd778401ee659bd30'],
        'general_posting' => ['app/Services/Finance/FinanceGeneralPostingService.php', '0d60e4c06899eaab476e0bf513d03a63cb1c54730c744404c0588b98a7891b23'],
        'general_ledger' => ['app/Services/Finance/FinanceGeneralLedgerService.php', '3e8a31d19afc13346585a44bbaf36dcd6aa39522b7661244640045226c38082f'],
    ];

    private const REQUIRED = [
        'finance_v11_company_coas', 'finance_companies',
        'finance_pt_journal_entries', 'finance_pt_journal_lines',
        'finance_general_postings', 'finance_general_posting_journals',
        'finance_journal_entries', 'finance_journal_entry_lines',
    ];

    public function __construct(private readonly PtGpGlStagingParityService $staging)
    {
    }

    public function evaluate(string $company, ?string $postingId = null): array
    {
        $company = strtoupper(trim($company));
        if ($company !== 'ALL' && !isset(self::EXPECTED[$company])) {
            throw new InvalidArgumentException('Gunakan ALL, BKJB, MDMF, atau APB.');
        }
        if ($postingId !== null && $company === 'ALL') {
            throw new InvalidArgumentException('Sampel GP harus menggunakan satu PT eksplisit.');
        }
        if ($postingId !== null && !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $postingId)) {
            throw new InvalidArgumentException('ID GP harus berupa ULID valid.');
        }

        $missing = [];
        foreach (self::REQUIRED as $table) {
            if (!Schema::hasTable($table)) $missing[] = $table;
        }
        $sources = [];
        foreach (self::SOURCE_HASHES as $name => [$path, $expected]) {
            $filename = base_path($path);
            $actual = is_file($filename) ? hash_file('sha256', $filename) : null;
            $sources[$name] = [
                'file_present' => $actual !== null,
                'source_fingerprint_unchanged' => $actual !== null && hash_equals($expected, $actual),
                'still_legacy' => true,
            ];
        }

        $companies = [];
        foreach ($company === 'ALL' ? array_keys(self::EXPECTED) : [$company] as $pt) {
            $all = 0;
            $postable = 0;
            if (Schema::hasTable('finance_v11_company_coas')) {
                $coa = DB::table('finance_v11_company_coas')->where('company_code', $pt);
                $all = (clone $coa)->count();
                $postable = (clone $coa)->where('is_active', true)->where('is_header', false)->where('is_postable', true)->count();
            }
            $ptEntriesExist = Schema::hasTable('finance_pt_journal_entries')
                ? DB::table('finance_pt_journal_entries')->where('company_code', $pt)->exists() : null;
            $companies[$pt] = [
                'master_accounts' => $all,
                'postable_accounts' => $postable,
                'master_ready' => $all === self::EXPECTED[$pt]['all'] && $postable === self::EXPECTED[$pt]['postable'],
                'pt_journal_has_entries' => $ptEntriesExist,
                'pt_journal_writer_armed' => false,
            ];
        }

        $blockers = [
            'SINGLE_WRITER_REPLACEMENT_NOT_IMPLEMENTED',
            'GP_GL_HISTORICAL_RECONCILIATION_AND_OPENING_BALANCE_NOT_SIGNED_OFF',
            'FINANCE_CONTROLLER_AND_DBA_SIGNOFF_REQUIRED',
            'PERIOD_LOCK_REVERSAL_CALLBACK_AND_IDEMPOTENCY_TESTS_PENDING',
            'SANCTUM_PT_SCOPE_MATRIX_AND_HTTP_401_403_TESTS_PENDING',
            'GOPAY_1040202_VS_10403_SETTLEMENT_PATH_REVIEW_REQUIRED',
        ];
        if ($missing !== []) $blockers[] = 'PT_JOURNAL_SCHEMA_OR_LEGACY_SOURCE_MISSING';
        foreach ($sources as $source) {
            if (!$source['source_fingerprint_unchanged']) {
                $blockers[] = 'CRITICAL_FINANCE_SOURCE_DRIFT_REVIEW_REQUIRED';
                break;
            }
        }
        foreach ($companies as $row) {
            if (!$row['master_ready']) $blockers[] = 'PT_COA_MASTER_INCOMPLETE';
            if ($row['pt_journal_has_entries'] === true) $blockers[] = 'PT_JOURNAL_NONEMPTY_RECONCILIATION_REQUIRED';
        }

        $sample = null;
        if ($postingId !== null && $missing === [] && $companies[$company]['master_ready']) {
            $sample = $this->staging->inspect($company, $postingId);
            if (($sample['findings'] ?? []) !== []) $blockers[] = 'SAMPLED_GP_GL_PARITY_REVIEW_REQUIRED';
        } elseif ($postingId !== null) {
            $blockers[] = 'SAMPLED_GP_NOT_INSPECTED_PRECONDITIONS_UNMET';
        }

        return [
            'contract' => 'ERP-COA-UNIFIED-PT-I04-P04',
            'mode' => 'READ_ONLY_CUTOVER_DESIGN_NO_HTTP',
            'status' => 'CUTOVER_NOT_ARMED_REVIEW_REQUIRED',
            'company_filter' => $company,
            'companies' => $companies,
            'missing_tables' => $missing,
            'critical_finance_sources' => $sources,
            'sampled_general_posting' => $sample,
            'single_writer_target' => 'GP_ATOMIC_PT_JOURNAL_ONLY',
            'gp_gl_legacy_runtime' => 'UNCHANGED',
            'apb_combined_with_bkjb_mdmf' => false,
            'bkjb_mdmf_combined_header_view_only' => true,
            'blockers' => array_values(array_unique($blockers)),
            'finance_dba_signoff_verified' => false,
            'http_scope_verified' => false,
            'posting_writer_switched' => false,
            'database_writes' => 0,
            'gp_drafts_created' => 0,
            'gl_writes' => 0,
            'next_step' => 'Review GP sample, legacy links, callbacks/reversals, opening balance, GoPay route, PT matrix and Finance/DBA signoff before separate atomic writer cutover.',
        ];
    }
}
