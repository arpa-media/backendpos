<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF12DReadinessService;
use Illuminate\Console\Command;

final class FinanceF12DReadOnlyAuditCommand extends Command
{
    protected $signature = 'finance:f12d-audit {--json : JSON read-only status}';
    protected $description = 'Read-only Finance GP/PT/legacy inventory, no POST and no scheduler writes';

    public function handle(FinanceF12DReadinessService $service): int
    {
        $report=$service->snapshot();
        $json=json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->line($json);
        return ($report['status']??null)==='SCHEMA_INCOMPLETE_SAFE_STOP' ? self::FAILURE : self::SUCCESS;
    }
}
