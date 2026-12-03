<?php

namespace App\Console\Commands;

use App\Services\Finance\PtJournalDraftPlanner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Read-only contract audit. No stage, post, reversal or delete action. */
final class ErpCoaUnifiedPtI04P02ContractAuditCommand extends Command
{
    protected $signature = 'erp-coa:pt-journal-contract {--company=ALL : ALL|BKJB|MDMF|APB} {--json}';
    protected $description = 'Validate PT CoA isolation, journal precision and writer cutover hold';

    private const COUNTS = [
        'BKJB' => ['all' => 523, 'postable' => 410],
        'MDMF' => ['all' => 475, 'postable' => 362],
        'APB' => ['all' => 415, 'postable' => 302],
    ];

    public function handle(): int
    {
        $filter = strtoupper(trim((string) $this->option('company')));
        if ($filter !== 'ALL' && !array_key_exists($filter, self::COUNTS)) {
            $this->error('Gunakan BKJB, MDMF, APB, atau ALL.');
            return self::FAILURE;
        }
        try {
            $companies = $filter === 'ALL' ? array_keys(self::COUNTS) : [$filter];
            $schema = Schema::hasTable('finance_v11_company_coas')
                && Schema::hasTable('finance_pt_journal_entries')
                && Schema::hasTable('finance_pt_journal_lines')
                && Schema::hasIndex('finance_v11_company_coas', 'ptj_i03_company_coa_pair_uq')
                && Schema::hasIndex('finance_pt_journal_entries', 'ptj_i03_entry_company_id_uq')
                && Schema::hasIndex('finance_pt_journal_lines', 'ptj_i03_line_no_uq');

            $companyData = [];
            foreach ($companies as $pt) {
                $all = 0;
                $postable = 0;
                $hasNewJournal = null;
                if (Schema::hasTable('finance_v11_company_coas')) {
                    $base = DB::table('finance_v11_company_coas')->where('company_code', $pt);
                    $all = (clone $base)->count();
                    $postable = (clone $base)->where('is_active', true)
                        ->where('is_header', false)->where('is_postable', true)->count();
                }
                if (Schema::hasTable('finance_pt_journal_entries')) {
                    $hasNewJournal = DB::table('finance_pt_journal_entries')
                        ->where('company_code', $pt)->exists();
                }
                $companyData[$pt] = [
                    'master_accounts' => $all,
                    'postable_accounts' => $postable,
                    'master_ready' => $all === self::COUNTS[$pt]['all']
                        && $postable === self::COUNTS[$pt]['postable'],
                    'new_journal_has_entries' => $hasNewJournal,
                ];
            }

            $writerFiles = [
                'journal' => 'Services/Finance/FinanceJournalService.php',
                'general_posting' => 'Services/Finance/FinanceGeneralPostingService.php',
                'general_ledger' => 'Services/Finance/FinanceGeneralLedgerService.php',
            ];
            $legacyReferences = [];
            foreach ($writerFiles as $role => $path) {
                $content = is_file(app_path($path)) ? file_get_contents(app_path($path)) : false;
                $legacyReferences[$role] = [
                    'source_present' => $content !== false,
                    'legacy_reference_present' => $content !== false
                        && str_contains($content, 'finance_journal_entries'),
                ];
            }

            $precision = [
                'one_rupiah' => PtJournalDraftPlanner::decimalToCents('1.00') === 100,
                'decimal_fraction' => PtJournalDraftPlanner::decimalToCents('2500000.05') === 250000005,
                'roundtrip' => PtJournalDraftPlanner::centsToDecimal(250000005) === '2500000.05',
            ];
            $masterReady = true;
            foreach ($companyData as $row) {
                if (!$row['master_ready']) $masterReady = false;
            }

            $result = [
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P02',
                'mode' => 'READ_ONLY_CONTRACT_TEST',
                'status' => $schema && $masterReady ? 'PT_CONTRACT_READY_POSTING_LOCKED'
                    : 'PT_CONTRACT_SOURCE_NOT_READY',
                'company_filter' => $filter,
                'schema_ready' => $schema,
                'companies' => $companyData,
                'precision_tests' => $precision,
                'legacy_source_references' => $legacyReferences,
                'posting_engine' => 'DENY_BY_DEFAULT',
                'writer_switched' => false,
                'gp_gl_reconciliation_approved' => false,
                'finance_dba_signoff_verified' => false,
                'apb_in_combined_report' => false,
                'database_writes' => 0,
                'journal_writes' => 0,
                'gp_drafts_created' => 0,
                'next_step' => 'Approve GP/GL reconciliation, scope and role tests, GoPay settlement path and single-writer cutover before live posting.',
            ];

            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } else {
                $this->info('Kontrak jurnal perusahaan: '.$result['status']);
                $this->warn('Tidak ada jurnal atau General Posting yang dibuat.');
            }
            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('Audit dihentikan: '.$error->getMessage());
            return self::FAILURE;
        }
    }
}
