<?php

namespace App\Console\Commands;

use App\Services\Finance\PtSingleWriterCutoverReadinessService;
use Illuminate\Console\Command;
use Throwable;

final class ErpCoaUnifiedPtI04P04CutoverPreparationCommand extends Command
{
    protected $signature = 'erp-coa:pt-single-writer-preflight
        {--company=ALL : ALL|BKJB|MDMF|APB}
        {--posting= : Optional exact GP ULID (requires one PT)}
        {--json : Machine-readable review}';
    protected $description = 'Read-only, permanently unarmed PT single-writer cutover preparation';

    public function handle(PtSingleWriterCutoverReadinessService $service): int
    {
        try {
            $posting = trim((string) ($this->option('posting') ?? ''));
            $report = $service->evaluate((string) $this->option('company'), $posting !== '' ? $posting : null);
            if ($this->option('json')) {
                $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                $this->warn('Cutover belum diaktifkan. Pemeriksaan persiapan saja.');
                foreach ($report['blockers'] as $blocker) $this->line('- '.$blocker);
            }
            return self::SUCCESS;
        } catch (Throwable $error) {
            $payload = [
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P04',
                'status' => 'SAFE_STOP',
                'reason' => $error->getMessage(),
                'writer_switched' => false,
                'database_writes' => 0,
                'gl_writes' => 0,
            ];
            if ($this->option('json')) {
                $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            } else {
                $this->error($error->getMessage());
            }
            return self::FAILURE;
        }
    }
}
