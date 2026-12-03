<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF15AHf07ActivationReadinessService;
use Illuminate\Console\Command;
use Throwable;

/** No --apply and no write path. Results never approve production cutover. */
final class FinanceF15AHf07ReadinessCommand extends Command
{
    protected $signature = 'finance:f15a-hf07-ready {--company=ALL} {--period=} {--posting=} {--reversal-date=} {--json}';
    protected $description = 'Read-only F15-A local writer preflight and remaining PT cutover blocker inventory';

    public function handle(FinanceF15AHf07ActivationReadinessService $service): int
    {
        try {
            $period = trim((string)$this->option('period'));
            $result = $service->audit(
                (string)$this->option('company'),
                $period !== '' ? $period : date('Y-m'),
                ($id = trim((string)$this->option('posting'))) !== '' ? $id : null,
                ($date = trim((string)$this->option('reversal-date'))) !== '' ? $date : null,
            );
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT
                | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->line(json_encode([
                'contract' => 'ERP-FIX-FINANCE-F15-A-HF07',
                'mode' => 'CLI_READ_ONLY_SAFE_STOP', 'status' => 'SAFE_STOP_REVIEW_REQUIRED',
                'message' => $error->getMessage(), 'database_writes' => 0,
                'production_writer_armed' => false,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::FAILURE;
        }
    }
}
