<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF03Hf03PtDomainJournalAdapter;
use App\Services\Finance\FinanceF15AHf02SalesSettlementLifecycleService;
use App\Services\Finance\FinanceF15ALocalGpWriterService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** No mutation and no POST: operator preflight for local I11/I12. */
final class FinanceF15AHf02SalesSettlementAuditCommand extends Command
{
    protected $signature = 'finance:f15a-hf02-audit {--company=BKJB} {--posting=} {--json}';
    protected $description = 'Read-only F15-A-HF02 Sales & H+1 Settlement PT callback audit';

    public function handle(): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $id = strtoupper(trim((string) $this->option('posting')));
        $lane = app(FinanceF15ALocalGpWriterService::class)->laneStatus();
        $needed = ['finance_general_postings', 'finance_v11_i11_sales_recon_links',
            'finance_reconciliations', 'finance_v11_i12_settlements',
            'finance_f07_settlement_draft_allocations', 'finance_f03_gp_v11_draft_lines',
            'finance_f03_hf03_pt_domain_journal_refs', 'finance_pt_journal_entries',
            'finance_pt_general_posting_links', 'finance_v1_i06_period_controls'];
        $missing = array_values(array_filter($needed, static fn (string $t): bool => !Schema::hasTable($t)));
        $findings = [];
        if (!in_array($company, ['BKJB','MDMF'], true)) $findings[] = 'PT_NOT_SUPPORTED';
        if (!$lane['enabled']) $findings[] = 'F15A_LOCAL_OPT_IN_OFF';
        if (!$lane['sales_settlement_domain_enabled']) $findings[] = 'HF02_I11_I12_OPT_IN_OFF';
        if ($missing !== []) $findings[] = 'MISSING_TABLES';
        $sample = null;
        if ($id !== '' && $missing === [] && in_array($company, ['BKJB','MDMF'], true)) {
            try {
                $gp = DB::table('finance_general_postings')->where('company_code', $company)
                    ->where('id', $id)->first();
                if (!$gp) {
                    $findings[] = 'GP_NOT_FOUND';
                } else {
                    $domain = app(FinanceF03Hf03PtDomainJournalAdapter::class)->inspect($company, $id);
                    $sample = ['gp_id' => $id, 'source_code' => $gp->source_code,
                        'gp_status' => $gp->status, 'domain_sources' => $domain['domain_sources'],
                        'domain_findings' => $domain['findings']];
                    if ($lane['sales_settlement_domain_enabled']) {
                        try {
                            $sample['callback_preflight'] = app(FinanceF15AHf02SalesSettlementLifecycleService::class)
                                ->preview($gp, $domain, $gp->status === 'POSTED' ? 'reverse' : 'post');
                        } catch (Throwable $error) {
                            $sample['callback_error'] = $error->getMessage();
                            $findings[] = 'CALLBACK_PREVIEW_BLOCKED';
                        }
                    }
                }
            } catch (Throwable $error) {
                $findings[] = 'AUDIT_EXCEPTION: '.$error->getMessage();
            }
        }
        $this->line(json_encode([
            'contract' => 'ERP-FIX-FINANCE-F15-A-HF02', 'mode' => 'CLI_READ_ONLY',
            'status' => $findings === [] ? 'LOCAL_SALES_SETTLEMENT_PREFLIGHT_PASS_RUNTIME_UAT_PENDING'
                : 'LOCAL_SALES_SETTLEMENT_PREFLIGHT_REVIEW_REQUIRED',
            'company_code' => $company, 'supported_modules' => ['I11_SALES', 'I12_F07_SETTLEMENT'],
            'other_domain_modules_armed' => false, 'lane' => $lane,
            'missing_tables' => $missing, 'sample_gp' => $sample, 'findings' => $findings,
            'legacy_journal_writes' => 0, 'database_writes' => 0,
            'gl_posted' => false, 'production_writer_armed' => false,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return self::SUCCESS;
    }
}
