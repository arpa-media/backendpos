<?php

namespace App\Console\Commands;

use App\Services\Finance\PtGpGlSqlConsumerContract;
use Illuminate\Console\Command;
use Throwable;

final class ErpCoaUnifiedPtI04P10SqlCutoverPreflightCommand extends Command
{
    protected $signature = 'erp-coa:pt-sql-cutover-preflight
        {--company=ALL : ALL, BKJB, MDMF, APB}
        {--posting= : General Posting ULID, bukan nomor PR}
        {--json : JSON output}';

    protected $description = 'Audit SQL atomic writer & GP/GL FK/consumer; read-only, production locked.';

    public function handle(PtGpGlSqlConsumerContract $auditor): int
    {
        try {
            $posting = trim((string) $this->option('posting'));
            $result = $auditor->inspect((string) $this->option('company'), $posting !== '' ? $posting : null);
            if ($this->option('json')) $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            else {
                $this->warn((string) $result['status']);
                foreach ($result['blocking_codes'] as $code) $this->line('- '.$code);
                $this->info('Writer dan GL produksi tidak diubah.');
            }
            return self::SUCCESS;
        } catch (Throwable $error) {
            $message = ['status' => 'SAFE_STOP', 'mode' => 'READ_ONLY', 'error' => $error->getMessage(), 'database_writes' => 0];
            if ($this->option('json')) $this->error(json_encode($message, JSON_UNESCAPED_SLASHES));
            else $this->error((string) $error->getMessage());
            return self::FAILURE;
        }
    }
}
