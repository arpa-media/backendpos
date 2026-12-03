<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF03Hf02CallbackFkCompatibilityService;
use Illuminate\Console\Command;
use Throwable;

/** Separate read-only CLI audit; intentionally not a posting or cutover command. */
final class FinanceF03Hf02CompatibilityCommand extends Command
{
    protected $signature = 'finance:f03-hf02-compat
        {--company=BKJB : BKJB / MDMF / APB}
        {--posting= : ULID of a single GP sample, optional}
        {--json : JSON output}';

    protected $description = 'READ ONLY: audit callback I11-I18, journal identity types and live FK inventory; PT cutover remains locked.';

    public function handle(FinanceF03Hf02CallbackFkCompatibilityService $service): int
    {
        try {
            $result = $service->inspect((string) $this->option('company'),
                $this->option('posting') ? (string) $this->option('posting') : null);
            $code = ($result['findings'] ?? []) === [] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $e) {
            $result = [
                'contract' => 'ERP-FIX-FINANCE-F03-HF02',
                'mode' => 'CLI_READ_ONLY_CALLBACK_FK_INVENTORY',
                'status' => 'SAFE_STOP_READ_ONLY_AUDIT_FAILED',
                'findings' => ['AUDIT_EXCEPTION: '.substr($e->getMessage(), 0, 260)],
                'writer_armed' => false,
                'database_writes' => 0,
                'gl_posted' => false,
            ];
            $code = self::FAILURE;
        }
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->line('F03-HF02: '.$result['status']);
            foreach (($result['findings'] ?? []) as $finding) $this->warn($finding);
            $this->warn('PT POST/CALLBACK CUTOVER: LOCKED. Tidak ada transaksi dibuat.');
        }
        return $code;
    }
}
