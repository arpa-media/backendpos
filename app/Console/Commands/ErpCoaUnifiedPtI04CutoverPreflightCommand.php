<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Pre-cutover audit only. No migration, writer switch, ledger mutation or HTTP exposure.
 */
final class ErpCoaUnifiedPtI04CutoverPreflightCommand extends Command
{
    protected $signature = 'erp-coa:pt-cutover-preflight {--company=ALL : ALL|BKJB|MDMF|APB} {--json}';
    protected $description = 'Read-only PT journal writer cutover gate and GL dependency review';

    private const EXPECTED = [
        'BKJB' => ['accounts' => 523, 'postable' => 410],
        'MDMF' => ['accounts' => 475, 'postable' => 362],
        'APB' => ['accounts' => 415, 'postable' => 302],
    ];

    public function handle(): int
    {
        $requested = strtoupper(trim((string) $this->option('company')));
        if ($requested !== 'ALL' && !array_key_exists($requested, self::EXPECTED)) {
            $this->error('Gunakan --company=BKJB, MDMF, APB atau ALL.');
            return self::FAILURE;
        }

        try {
            $selected = $requested === 'ALL' ? array_keys(self::EXPECTED) : [$requested];
            $tables = [
                'finance_companies', 'finance_v11_company_coas',
                'finance_pt_journal_entries', 'finance_pt_journal_lines',
                'finance_chart_of_accounts', 'finance_journal_entries',
                'finance_journal_entry_lines', 'finance_general_postings',
                'finance_general_posting_journals',
            ];
            $present = [];
            foreach ($tables as $table) {
                $present[$table] = Schema::hasTable($table);
            }

            $schemaReady = $present['finance_v11_company_coas']
                && $present['finance_pt_journal_entries']
                && $present['finance_pt_journal_lines']
                && Schema::hasIndex('finance_v11_company_coas', 'ptj_i03_company_coa_pair_uq')
                && Schema::hasIndex('finance_pt_journal_entries', 'ptj_i03_entry_company_id_uq')
                && Schema::hasIndex('finance_pt_journal_lines', 'ptj_i03_line_no_uq');

            $companies = [];
            $blockers = [];
            if (!$schemaReady) {
                $blockers[] = 'PT_JOURNAL_SCHEMA_NOT_READY';
            }
            foreach ($selected as $pt) {
                $expected = self::EXPECTED[$pt];
                $found = 0;
                $postable = 0;
                $companyExists = false;
                $newEntries = null;
                $newLines = null;

                if ($present['finance_companies']) {
                    $companyExists = DB::table('finance_companies')
                        ->where('code', $pt)->where('is_active', true)->exists();
                }
                if ($present['finance_v11_company_coas']) {
                    $base = DB::table('finance_v11_company_coas')->where('company_code', $pt);
                    $found = (clone $base)->count();
                    $postable = (clone $base)->where('is_active', true)
                        ->where('is_header', false)->where('is_postable', true)->count();
                }
                if ($present['finance_pt_journal_entries']) {
                    $newEntries = DB::table('finance_pt_journal_entries')
                        ->where('company_code', $pt)->exists();
                }
                if ($present['finance_pt_journal_lines']) {
                    $newLines = DB::table('finance_pt_journal_lines')
                        ->where('company_code', $pt)->exists();
                }
                $ready = $companyExists
                    && $found === $expected['accounts']
                    && $postable === $expected['postable'];
                if (!$ready) {
                    $blockers[] = $pt.'_MASTER_IMPORT_OR_COMPANY_NOT_READY';
                }
                if ($newEntries === true || $newLines === true) {
                    $blockers[] = $pt.'_NEW_LEDGER_ALREADY_CONTAINS_DATA_REVIEW_REQUIRED';
                }
                $companies[$pt] = [
                    'company_active' => $companyExists,
                    'master_accounts' => $found,
                    'postable_accounts' => $postable,
                    'expected_master_accounts' => $expected['accounts'],
                    'expected_postable_accounts' => $expected['postable'],
                    'master_ready' => $ready,
                    'new_journal_has_any_entry' => $newEntries,
                    'new_journal_has_any_line' => $newLines,
                ];
            }

            // Source-contract evidence is exact and local; it never scans ledger rows.
            $contracts = [
                'journal_writer' => [
                    'path' => 'Services/Finance/FinanceJournalService.php',
                    'legacy_token' => "DB::table('finance_journal_entries')",
                ],
                'general_posting' => [
                    'path' => 'Services/Finance/FinanceGeneralPostingService.php',
                    'legacy_token' => 'finance_journal_entries',
                ],
                'general_ledger' => [
                    'path' => 'Services/Finance/FinanceGeneralLedgerService.php',
                    'legacy_token' => 'finance_journal_entry_lines',
                ],
            ];
            $sourceChecks = [];
            foreach ($contracts as $name => $contract) {
                $path = app_path($contract['path']);
                $text = is_file($path) ? file_get_contents($path) : false;
                $exists = $text !== false;
                $legacyReferenced = $exists && str_contains($text, $contract['legacy_token']);
                $sourceChecks[$name] = [
                    'file_present' => $exists,
                    'references_legacy' => $legacyReferenced,
                    'sha256' => $exists ? hash('sha256', $text) : null,
                ];
                if (!$exists) {
                    $blockers[] = 'CRITICAL_FINANCE_SOURCE_MISSING_'.$name;
                } elseif ($legacyReferenced) {
                    $blockers[] = 'CRITICAL_FINANCE_SOURCE_STILL_USES_LEGACY_'.$name;
                }
            }

            // No source of truth exists yet for proof of historical balances,
            // 1040202 vs 10403 mapping, period cutoff and written signoff.
            $blockers[] = 'GO_PAY_1040202_VS_10403_FUNCTION_UNCONFIRMED';
            $blockers[] = 'GP_GL_HISTORICAL_RECONCILIATION_NOT_ATTESTED';
            $blockers[] = 'FINANCE_DBA_CUTOVER_SIGNOFF_PENDING';
            $blockers[] = 'HTTP_SCOPE_AND_ROLE_REGRESSION_PENDING';

            $result = [
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P01',
                'mode' => 'READ_ONLY_PRE_CUTOVER',
                'status' => 'CUTOVER_BLOCKED_REVIEW_REQUIRED',
                'company_filter' => $requested,
                'schema_ready' => $schemaReady,
                'missing_tables' => array_keys(array_filter($present, static fn (bool $ok): bool => !$ok)),
                'companies' => $companies,
                'critical_source_contracts' => $sourceChecks,
                'blocking_codes' => array_values(array_unique($blockers)),
                'legacy_writer' => 'UNCHANGED',
                'company_writer_armed' => false,
                'legacy_journal_deleted' => false,
                'database_writes' => 0,
                'gp_drafts_created' => 0,
                'gl_writes' => 0,
                'live_http_verified' => false,
                'next_step' => 'Verify MDMF/APB imports, classify 10403 vs 1040202, reconcile GP/GL and approve a separately gated writer replacement.',
            ];

            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $this->line('Persiapan jurnal perusahaan: '.$result['status']);
                foreach ($companies as $pt => $row) {
                    $this->line($pt.': '.$row['master_accounts'].' akun; '.$row['postable_accounts'].' dapat diposting; '.($row['master_ready'] ? 'siap' : 'belum siap'));
                }
                $this->warn('Posting baru belum diaktifkan; audit ini tidak menulis jurnal.');
            }
            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('Cutover audit stopped: '.$error->getMessage());
            return self::FAILURE;
        }
    }
}
