<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpFixPostingPurchasing\I04UatHf04aSurplusFlowAuditService;
use Illuminate\Console\Command;
use Throwable;

final class ErpFixPurchasingI04UatHf04aSurplusFlowAuditCommand extends Command
{
    protected $signature = 'erp:fix-purchasing-i04-uat-hf04a-surplus-audit
        {--company= : BKJB / MDMF / APB}
        {--request= : ULID pengajuan; kosong jika memakai --list}
        {--list : Cari 20 pengajuan LEBIH terbaru untuk PT tersebut}
        {--json : Output JSON}';

    protected $description = 'Audit READ_ONLY alur pengembalian tanpa Finance Approver khusus rekening.';

    public function handle(I04UatHf04aSurplusFlowAuditService $audit): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $request = strtoupper(trim((string) $this->option('request')));
        $list = (bool) $this->option('list');
        try {
            if ($list && $request !== '') {
                $result = ['contract' => 'ERP-FIX-POSTING-PURCHASING-I04-UAT-HF04A',
                    'status' => 'SAFE_STOP', 'mode' => 'READ_ONLY', 'database_writes' => 0,
                    'blockers' => ['USE_EITHER_LIST_OR_REQUEST_NOT_BOTH']];
            } else {
                $result = $audit->inspect($company, $request !== '' ? $request : null, $list);
            }
        } catch (Throwable $e) {
            $result = ['contract' => 'ERP-FIX-POSTING-PURCHASING-I04-UAT-HF04A',
                'status' => 'SAFE_STOP_RUNTIME_DIAGNOSTIC', 'mode' => 'READ_ONLY',
                'database_writes' => 0,
                'message' => 'Audit read-only tidak dapat menyelesaikan query. Periksa schema atau koneksi database.',
                'exception_class' => get_class($e)];
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return str_starts_with((string) ($result['status'] ?? ''), 'SAFE_STOP') ? self::FAILURE : self::SUCCESS;
    }
}
