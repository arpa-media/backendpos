<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpRaV1\I16FinanceReportParityService;
use Illuminate\Console\Command;
use Throwable;

final class ErpRaV1I16FinanceReportParityCommand extends Command
{
    protected $signature = 'erp-ra:i16-report-parity
        {--company= : BKJB atau MDMF}
        {--date-from= : Awal periode journal date YYYY-MM-DD}
        {--date-to= : Akhir periode journal date YYYY-MM-DD}
        {--marking=UNMARKING : ALL/MARKING/UNMARKING}
        {--json : Output JSON}';

    protected $description = 'I16 read-only trial balance and report CoA PT parity; never activate GL/report writer.';

    public function handle(I16FinanceReportParityService $service): int
    {
        try {
            $dateFrom = (string) ($this->option('date-from') ?: now('Asia/Jakarta')->startOfMonth()->toDateString());
            $dateTo = (string) ($this->option('date-to') ?: now('Asia/Jakarta')->toDateString());
            $result = $service->audit(strtoupper((string) $this->option('company')),
                $dateFrom, $dateTo, strtoupper((string) $this->option('marking')));
        } catch (Throwable $e) {
            $result = ['contract' => 'ERP-RA-V1-I16', 'status' => 'SAFE_STOP',
                'gate' => 'NO_GO', 'error' => $e->getMessage(),
                'database_writes' => 0, 'auto_post_gl' => false];
        }
        if ((bool) $this->option('json')) $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        else {
            $this->info('I16 '.$result['status'].' · '.$result['gate']);
            foreach (($result['issues'] ?? []) as $issue) $this->warn($issue);
            if (isset($result['error'])) $this->error($result['error']);
        }
        // Nonzero only on execution failure; a complete audit is still NO_GO pending UAT.
        return ($result['status'] ?? '') === 'SAFE_STOP' ? self::FAILURE : self::SUCCESS;
    }
}
