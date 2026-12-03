<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpFixPostingPurchasing\I04UatHf04c01ReceiptPostingAuditService;
use Illuminate\Console\Command;
use Throwable;

final class ErpFixPurchasingI04UatHf04c01ReceiptPostingAuditCommand extends Command
{
    protected $signature = 'erp:fix-purchasing-i04-uat-hf04c01-receipt-posting-audit
        {--company= : Exact BKJB}
        {--request= : Exact ULID audited I12 request}
        {--json : Output JSON}';

    protected $description = 'HF04C01 READ_ONLY: official GR number, receipt evidence, bank mapping, Purchasing and GP lineage.';

    public function handle(I04UatHf04c01ReceiptPostingAuditService $audit): int
    {
        try {
            $result = $audit->inspect(strtoupper(trim((string) $this->option('company'))),
                strtoupper(trim((string) $this->option('request'))));
        } catch (Throwable $e) {
            $result = [
                'contract' => I04UatHf04c01ReceiptPostingAuditService::CONTRACT,
                'mode' => 'READ_ONLY', 'status' => 'SAFE_STOP_RUNTIME_DIAGNOSTIC',
                'database_writes' => 0, 'gl_writes' => 0,
                'exception_class' => get_class($e),
                'message' => 'Skema runtime atau dependensi berbeda. Tidak ada perubahan data; kirim error dan output untuk audit.',
            ];
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return str_starts_with((string) ($result['status'] ?? ''), 'SAFE_STOP') ? self::FAILURE : self::SUCCESS;
    }
}
