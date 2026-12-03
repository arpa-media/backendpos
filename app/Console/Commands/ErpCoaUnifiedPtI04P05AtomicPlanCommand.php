<?php

namespace App\Console\Commands;

use App\Services\Finance\PtGpAtomicWriteSetPlanner;
use Illuminate\Console\Command;
use Throwable;

final class ErpCoaUnifiedPtI04P05AtomicPlanCommand extends Command
{
    protected $signature = 'erp-coa:pt-atomic-write-plan
        {--company= : BKJB|MDMF|APB}
        {--posting= : Exact General Posting ULID}
        {--json : Machine-readable report}';
    protected $description = 'Read-only proposed GP to PT journal atomic write-set, permanently unarmed';

    public function handle(PtGpAtomicWriteSetPlanner $planner): int
    {
        try {
            $report = $planner->preview((string) ($this->option('company') ?? ''),
                (string) ($this->option('posting') ?? ''));
            if ($this->option('json')) {
                $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                $this->warn('Cutover terkunci: rencana jurnal saja, tanpa perubahan database.');
                foreach ($report['blockers'] as $blocker) $this->line('- '.$blocker);
            }
            return self::SUCCESS;
        } catch (Throwable $error) {
            $result = [
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P05',
                'status' => 'SAFE_STOP',
                'reason' => $error->getMessage(),
                'mode' => 'READ_ONLY',
                'database_writes' => 0,
                'pt_journal_rows_created' => 0,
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
