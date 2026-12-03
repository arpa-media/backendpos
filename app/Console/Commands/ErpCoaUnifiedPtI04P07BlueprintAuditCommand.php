<?php

namespace App\Console\Commands;

use App\Services\Finance\PtGpAtomicWriteSetPlanner;
use App\Services\Finance\PtSingleWriterCallbackParityAudit;
use App\Services\Finance\PtSingleWriterTransactionBlueprint;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ErpCoaUnifiedPtI04P07BlueprintAuditCommand extends Command
{
    protected $signature = 'erp-coa:pt-writer-blueprint-audit
        {--company= : BKJB|MDMF|APB}
        {--posting= : Exact GP ULID}
        {--json : Machine-readable report}';
    protected $description = 'Read-only PT writer blueprint with legacy callback inventory';

    public function handle(
        PtGpAtomicWriteSetPlanner $planner,
        PtSingleWriterTransactionBlueprint $blueprint,
        PtSingleWriterCallbackParityAudit $callbackAudit
    ): int {
        try {
            $company = strtoupper(trim((string) ($this->option('company') ?? '')));
            $postingId = (string) ($this->option('posting') ?? '');
            $plan = $planner->preview($company, $postingId);
            $callbacks = $callbackAudit->inspect();
            $blocks = $plan['blockers'] ?? [];
            $resultBlueprint = null;
            if (($plan['planned_pt_journal'] ?? null) !== null && ($plan['parity_findings'] ?? []) === []) {
                $gp = DB::table('finance_general_postings')->where('company_code', $company)
                    ->where('id', $postingId)->first(['id', 'company_code', 'status', 'posting_version', 'source_key', 'source_fingerprint']);
                if ($gp) {
                    try {
                        $resultBlueprint = $blueprint->build((array) $gp, $plan['planned_pt_journal']);
                    } catch (Throwable $e) {
                        $blocks[] = 'BLUEPRINT_VALIDATION_FAILED';
                    }
                }
            } else {
                $blocks[] = 'GP_MAPPING_OR_BALANCE_PARITY_REQUIRED';
            }
            if (!$callbacks['legacy_before_after_hooks_complete']) $blocks[] = 'LEGACY_HOOK_SOURCE_MISSING';
            $blocks[] = 'PT_CALLBACK_ID_COMPATIBILITY_NOT_APPROVED';
            $blocks[] = 'HISTORICAL_GP_GL_AND_OPENING_BALANCE_SIGNOFF_REQUIRED';
            $blocks[] = 'FINANCE_DBA_AND_SANCTUM_MATRIX_CUTOVER_SIGNOFF_REQUIRED';
            $result = [
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P07',
                'status' => 'BLUEPRINT_ONLY_LIVE_WRITER_LOCKED',
                'mode' => 'READ_ONLY_NO_HTTP',
                'company_code' => $company,
                'general_posting_id' => $postingId,
                'blueprint' => $resultBlueprint,
                'callbacks' => $callbacks,
                'blockers' => array_values(array_unique($blocks)),
                'active_gp_writer' => 'LEGACY_UNCHANGED',
                'active_gl_reader' => 'LEGACY_UNCHANGED',
                'posting_activated' => false,
                'database_writes' => 0,
                'gp_drafts_created' => 0,
                'gl_writes' => 0,
            ];
            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                $this->warn('Blueprint only: production writer is locked.');
                foreach ($result['blockers'] as $block) $this->line('- '.$block);
            }
            return self::SUCCESS;
        } catch (Throwable $error) {
            $result = [
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P07',
                'status' => 'SAFE_STOP',
                'reason' => $error->getMessage(),
                'database_writes' => 0,
                'gl_writes' => 0,
            ];
            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            } else {
                $this->error($error->getMessage());
            }
            return self::FAILURE;
        }
    }
}
