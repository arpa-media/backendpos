<?php

namespace App\Console\Commands;

use App\Services\Finance\PtGpAtomicWriteSetPlanner;
use App\Services\Finance\PtGpLedgerConsumerCompatibilityService;
use App\Services\Finance\PtSingleWriterCandidateExecutor;
use App\Services\Finance\PtSingleWriterCallbackParityAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Read-only real GP inspection + fully in-memory transaction rehearsal. */
final class ErpCoaUnifiedPtI04P08CandidateSimulationCommand extends Command
{
    protected $signature = 'erp-coa:pt-atomic-candidate-simulate
        {--company= : BKJB|MDMF|APB}
        {--posting= : Existing General Posting ULID}
        {--json : JSON report}';
    protected $description = 'Preview an atomic PT journal writer transaction without touching the DB';

    public function handle(
        PtGpAtomicWriteSetPlanner $planner,
        PtGpLedgerConsumerCompatibilityService $consumer,
        PtSingleWriterCallbackParityAudit $callbacks,
        PtSingleWriterCandidateExecutor $candidate
    ): int {
        $company = strtoupper(trim((string) ($this->option('company') ?? '')));
        $postingId = trim((string) ($this->option('posting') ?? ''));
        try {
            $plan = $planner->preview($company, $postingId);
            $classification = $consumer->inspect($company, $postingId);
            $hookAudit = $callbacks->inspect();
            $findings = [];
            $rehearsal = null;

            if (!($plan['link_schema_ready'] ?? false)) $findings[] = 'P05_PT_GP_LINK_MIGRATION_PENDING';
            if (($plan['planned_pt_journal'] ?? null) === null || ($plan['parity_findings'] ?? []) !== []) {
                $findings[] = 'PT_COA_MAPPING_OR_GP_PARITY_REVIEW_REQUIRED';
            }
            if (($classification['legacy_journal_links'] ?? []) !== [] || ($classification['pt_journal_links'] ?? []) !== []) {
                $findings[] = 'GP_ALREADY_HAS_JOURNAL_HISTORY_REQUIRES_RECONCILIATION';
            }
            if (!($hookAudit['legacy_before_after_hooks_complete'] ?? false)) $findings[] = 'LEGACY_CALLBACK_INVENTORY_DRIFT';

            if ($findings === []) {
                $gp = DB::table('finance_general_postings')->where('company_code', $company)
                    ->where('id', $postingId)->first(['id', 'company_code', 'status', 'posting_version', 'source_key', 'source_fingerprint']);
                if (!$gp) {
                    $findings[] = 'GENERAL_POSTING_NOT_FOUND';
                } else {
                    $rehearsal = $candidate->simulate((array) $gp, $plan['planned_pt_journal']);
                }
            }

            // Simulator never invokes the real I11-I18 callbacks and never
            // determines effective HTTP scope or authorizes Finance postings.
            $result = [
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P08',
                'mode' => 'REAL_GP_READ_ONLY_MEMORY_WRITER_SIMULATION',
                'status' => $rehearsal ? 'REHEARSAL_PASS_PRODUCTION_LOCKED' : 'REHEARSAL_REVIEW_REQUIRED',
                'company_code' => $company,
                'general_posting_id' => $postingId,
                'candidate' => $rehearsal,
                'blocking_codes' => array_values(array_unique(array_merge(
                    $findings,
                    ['REAL_CALLBACK_PT_ID_ADAPTERS_NOT_IMPLEMENTED',
                     'PRODUCTION_GP_GL_CONSUMER_CUTOVER_NOT_IMPLEMENTED',
                     'PERIOD_REVERSAL_HTTP_SCOPE_AND_FINANCE_DBA_SIGNOFF_REQUIRED']
                ))),
                'production_gate' => 'PERMANENTLY_LOCKED_P04',
                'legacy_gp_writer' => 'UNCHANGED',
                'legacy_gl_consumer' => 'UNCHANGED',
                'runtime_http_verified' => false,
                'database_writes' => 0,
                'gp_drafts_created' => 0,
                'gl_writes' => 0,
            ];
            $this->emitResult($result);
            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->emitResult([
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P08',
                'mode' => 'READ_ONLY',
                'status' => 'SAFE_STOP',
                'reason' => $error->getMessage(),
                'production_gate' => 'PERMANENTLY_LOCKED_P04',
                'database_writes' => 0,
                'gl_writes' => 0,
            ]);
            return self::FAILURE;
        }
    }

    private function emitResult(array $result): void
    {
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info((string) ($result['status'] ?? 'SAFE_STOP'));
            foreach ($result['blocking_codes'] ?? [] as $finding) $this->warn('- '.$finding);
            if (isset($result['reason'])) $this->error((string) $result['reason']);
        }
    }
}
