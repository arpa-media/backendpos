<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF03Hf02CallbackFkCompatibilityService;
use App\Services\Finance\FinanceF03Hf04PtCallbackBridge;
use App\Services\Finance\FinanceF03Hf04PtLedgerConsumerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Operator-only proof of staged PT reader/callback contracts. Never calls a writer. */
final class FinanceF03Hf04CompatibilityAuditCommand extends Command
{
    protected $signature = 'finance:f03-hf04-audit
        {--company=BKJB : BKJB / MDMF / APB}
        {--posting= : Existing sample GP ULID}
        {--reconciliation-link= : Optional existing I11 link ULID for PT revenue audit}
        {--json : JSON output}';

    protected $description = 'READ-ONLY HF04 callback plan and I12/I17 PT ledger consumers; production posting remains locked.';

    public function handle(
        FinanceF03Hf02CallbackFkCompatibilityService $baseline,
        FinanceF03Hf04PtCallbackBridge $callbacks,
        FinanceF03Hf04PtLedgerConsumerService $consumers
    ): int {
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            if (!in_array($company, ['BKJB','MDMF','APB'], true)) {
                throw new \InvalidArgumentException('PT harus BKJB/MDMF/APB.');
            }
            $posting = trim((string) $this->option('posting'));
            $inventory = $baseline->inspect($company, $posting === '' ? null : $posting);
            $plan = $posting === '' ? null : $callbacks->preview($company, $posting);
            $outlet = $posting === '' ? null : DB::table('finance_general_postings')
                ->where('company_code', $company)->where('id', $posting)->value('outlet_id');
            $sources = $outlet ? $consumers->settlementSources($company, [(string) $outlet]) : [];
            $linkId = trim((string) $this->option('reconciliation-link'));
            $revenue = $linkId !== '' ? $consumers->reclassRevenue($company, $linkId) : null;
            $sidecarCount = DB::table('finance_f03_hf03_pt_domain_journal_refs')
                ->where('company_code', $company)->count();
            $findings = $inventory['findings'] ?? [];
            foreach ($plan['findings'] ?? [] as $finding) $findings[] = 'CALLBACK_PLAN_'.$finding;
            if ($sidecarCount !== 0) $findings[] = 'PT_DOMAIN_ROWS_EXIST_WHILE_PRODUCTION_CUTOVER_LOCKED';
            $modules = $inventory['callback_coverage'] ?? [];
            if (count($modules) !== 8) $findings[] = 'CALLBACK_SOURCE_COVERAGE_NOT_EIGHT';
            $status = $findings === []
                ? 'PT_CALLBACK_AND_CONSUMER_ADAPTER_AUDIT_PASS_CUTOVER_LOCKED'
                : 'PT_CALLBACK_AND_CONSUMER_ADAPTER_REVIEW_REQUIRED_CUTOVER_LOCKED';
            $result = [
                'contract' => 'ERP-FIX-FINANCE-F03-HF04',
                'mode' => 'CLI_READ_ONLY_PT_CALLBACK_AND_CONSUMER_AUDIT',
                'status' => $status,
                'company_code' => $company,
                'callback_source_count' => count($modules),
                'callback_plan' => $plan,
                'i12_pt_settlement_source_sample_count' => count($sources),
                'i12_pt_settlement_source_sample' => $sources,
                'i17_pt_revenue_sample' => $revenue,
                'i17_sample_skipped' => $linkId === '',
                'hf03_pt_domain_ref_count' => $sidecarCount,
                'findings' => array_values(array_unique($findings)),
                'blocking_codes' => [
                    'PRODUCTION_I11_I18_CALLBACK_DISPATCH_NOT_SWITCHED',
                    'PRODUCTION_I12_I17_READERS_NOT_SWITCHED',
                    'GP_PT_SINGLE_WRITER_AND_GL_CONSUMER_LOCKED',
                    'DOMAIN_LIFECYCLE_PERIOD_HTTP_SPATIE_NEGATIVE_TESTS_PENDING',
                    'HISTORICAL_GL_OPENING_BALANCE_AND_TRIAL_BALANCE_SIGNOFF_PENDING',
                    'FINANCE_CONTROLLER_AND_DBA_SIGNOFF_PENDING',
                ],
                'pt_callback_atomic_write_armed' => false,
                'pt_i12_i17_production_reader_switched' => false,
                'database_writes' => 0,
                'gl_posted' => false,
                'next' => 'Certify domain lifecycle and PT readers with realistic posted/reversed staging fixtures before separately approved writer cutover.',
            ];
            $exit = $findings === [] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $error) {
            $result = [
                'contract' => 'ERP-FIX-FINANCE-F03-HF04',
                'mode' => 'CLI_READ_ONLY_PT_CALLBACK_AND_CONSUMER_AUDIT',
                'status' => 'SAFE_STOP_READ_ONLY_AUDIT_FAILED',
                'findings' => [substr($error->getMessage(), 0, 250)],
                'database_writes' => 0,
                'gl_posted' => false,
            ];
            $exit = self::FAILURE;
        }
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line('F03-HF04 '.$result['status']);
            foreach ($result['findings'] as $issue) $this->warn((string) $issue);
            $this->warn('PT writer/callback remains LOCKED. No database mutation.');
        }
        return $exit;
    }
}
