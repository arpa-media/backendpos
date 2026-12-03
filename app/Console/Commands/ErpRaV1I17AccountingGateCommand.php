<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpRaV1\I17AccountingGateService;
use Illuminate\Console\Command;
use Throwable;

final class ErpRaV1I17AccountingGateCommand extends Command
{
    protected $signature = 'erp-ra:i17-accounting-gate
        {--company= : BKJB or MDMF}
        {--date-from= : YYYY-MM-DD}
        {--date-to= : YYYY-MM-DD}
        {--marking=UNMARKING : UNMARKING, MARKING or ALL}
        {--json : Structured read-only output}';
    protected $description = 'I17 company CoA finance parity, single-writer and UAT preflight; no mutations';

    public function handle(I17AccountingGateService $service): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $from = (string) $this->option('date-from');
        $to = (string) $this->option('date-to');
        $marking = strtoupper(trim((string) $this->option('marking')));
        if (!in_array($company, ['BKJB','MDMF'], true)
            || !in_array($marking, ['UNMARKING','MARKING','ALL'], true)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $to) || $from > $to) {
            $this->error('Valid --company, --date-from, --date-to, --marking required.');
            return self::FAILURE;
        }
        try {
            $result = $service->audit($company, $from, $to, $marking, null, true);
        } catch (Throwable $e) {
            $result = ['contract' => 'ERP-RA-V1-I17', 'mode' => 'READ_ONLY',
                'status' => 'BLOCKED', 'issues' => ['AUDIT_EXECUTION_ERROR'],
                'error_class' => class_basename($e), 'database_writes' => 0,
                'gate' => 'NO_GO_PROD'];
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return $result['status'] === 'PARITY_CANDIDATE' ? self::SUCCESS : self::FAILURE;
    }
}
