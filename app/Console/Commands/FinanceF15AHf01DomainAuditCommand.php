<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF03Hf03PtDomainJournalAdapter;
use App\Services\Finance\FinanceF15AHf01PtDomainLifecycleService;
use App\Services\Finance\FinanceF15ALocalGpWriterService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Read-only status inspection; it never posts, reverses or opens periods. */
final class FinanceF15AHf01DomainAuditCommand extends Command
{
    protected $signature = 'finance:f15a-hf01-audit {--company=BKJB} {--posting=} {--json}';
    protected $description = 'Read-only I18 local PT callback preflight (no journal writes)';

    public function handle(): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $id = strtoupper(trim((string) $this->option('posting')));
        $lane = app(FinanceF15ALocalGpWriterService::class)->laneStatus();
        $tables = ['finance_f03_hf03_pt_domain_journal_refs', 'finance_v11_i18_events',
            'finance_f03_gp_v11_draft_lines','finance_pt_journal_entries',
            'finance_pt_general_posting_links', 'finance_v1_i06_period_controls'];
        $missing = array_values(array_filter($tables, static fn (string $table): bool => !Schema::hasTable($table)));
        $sample = null;
        $findings = [];
        if (!in_array($company, ['BKJB', 'MDMF'], true)) $findings[] = 'ONLY_BKJB_MDMF';
        if (!$lane['enabled']) $findings[] = 'F15A_LOCAL_WRITER_NOT_ENABLED';
        if (!$lane['petty_cash_domain_enabled']) $findings[] = 'HF01_I18_OPT_IN_OFF';
        if ($missing !== []) $findings[] = 'REQUIRED_TABLES_MISSING';
        if ($id !== '' && $missing === [] && in_array($company, ['BKJB','MDMF'], true)) {
            try {
                $gp = DB::table('finance_general_postings')->where('id', $id)
                    ->where('company_code', $company)->first();
                if (!$gp) {
                    $findings[] = 'GP_NOT_FOUND_FOR_PT';
                } else {
                    $domain = app(FinanceF03Hf03PtDomainJournalAdapter::class)->inspect($company, $id);
                    $sample = ['gp_id' => $id, 'gp_status' => (string) $gp->status,
                        'version' => (int) $gp->posting_version,
                        'source_code' => (string) $gp->source_code,
                        'domain_modules' => array_column($domain['domain_sources'], 'module'),
                        'domain_findings' => $domain['findings'],
                        'callback_preflight' => null];
                    $action = $gp->status === 'POSTED' ? 'reverse' : 'post';
                    if ($lane['petty_cash_domain_enabled']) {
                        try {
                            $sample['callback_preflight'] = app(FinanceF15AHf01PtDomainLifecycleService::class)
                                ->preview($gp, $domain, $action);
                        } catch (Throwable $error) {
                            $sample['callback_error'] = $error->getMessage();
                            $findings[] = 'DOMAIN_CALLBACK_PREFLIGHT_FAILED';
                        }
                    }
                }
            } catch (Throwable $error) {
                $findings[] = 'DOMAIN_AUDIT_ERROR: '.$error->getMessage();
            }
        }
        $result = [
            'contract' => 'ERP-FIX-FINANCE-F15-A-HF01',
            'mode' => 'READ_ONLY',
            'status' => $findings === [] ? 'LOCAL_I18_CALLBACK_PREFLIGHT_READY_UAT_PENDING'
                : 'LOCAL_I18_CALLBACK_PREFLIGHT_REVIEW_REQUIRED',
            'company_code' => $company,
            'supported_module' => 'I18_PETTY_CASH_ONLY',
            'unsupported_modules' => ['I11','I12','I13','I14','I15','I16','I17'],
            'lane' => $lane,
            'required_tables_missing' => $missing,
            'sample_gp' => $sample,
            'findings' => $findings,
            'database_writes' => 0,
            'gl_posted' => false,
            'production_writer_armed' => false,
        ];
        $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return self::SUCCESS;
    }
}
