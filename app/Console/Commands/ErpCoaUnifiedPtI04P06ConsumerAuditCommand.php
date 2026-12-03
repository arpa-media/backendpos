<?php

namespace App\Console\Commands;

use App\Services\Finance\PtGpLedgerConsumerCompatibilityService;
use Illuminate\Console\Command;
use Throwable;

final class ErpCoaUnifiedPtI04P06ConsumerAuditCommand extends Command
{
    protected $signature = 'erp-coa:pt-gp-gl-consumer-audit
        {--company= : BKJB|MDMF|APB}
        {--posting= : Exact GP ULID}
        {--json : JSON output}';
    protected $description = 'Read-only consumer compatibility, one GP and one PT; no journal posting';

    public function handle(PtGpLedgerConsumerCompatibilityService $service): int
    {
        try {
            $report = $service->inspect((string) ($this->option('company') ?? ''),
                (string) ($this->option('posting') ?? ''));
            if ($this->option('json')) {
                $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                $this->info($report['source_classification']);
                foreach ($report['issues'] as $issue) $this->warn($issue);
            }
            return self::SUCCESS;
        } catch (Throwable $error) {
            $result = [
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P06',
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
