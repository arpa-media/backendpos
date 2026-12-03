<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF14BClosingParityService;
use Illuminate\Console\Command;
use Throwable;

final class FinanceF14BClosingParityAuditCommand extends Command
{
    protected $signature = 'finance:f14b-audit {--company=ALL} {--from=} {--to=} {--json}';
    protected $description = 'Read-only per-PT closing, report parity and practical cutover blockers';

    public function handle(FinanceF14BClosingParityService $service): int
    {
        $from = (string)($this->option('from') ?: date('Y-01-01'));
        $to = (string)($this->option('to') ?: date('Y-m-d'));
        $company = strtoupper((string)$this->option('company'));
        try {
            $report = $service->report(['company'=>$company,'date_from'=>$from,'date_to'=>$to]);
        } catch(Throwable $e) {
            $report = ['contract'=>'ERP-FIX-FINANCE-F14-B','mode'=>'CLI_READ_ONLY',
                'status'=>'READ_ONLY_AUDIT_FAILED','error'=>$e->getMessage(),
                'database_writes'=>0,'gl_posted'=>false,'accounting_certified'=>false];
            $this->line(json_encode($report, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
            return self::FAILURE;
        }
        $this->line(json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
        return self::SUCCESS;
    }
}
