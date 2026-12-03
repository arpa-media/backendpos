<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PurchasingV2\ErpPdFlowV2I11Hf03GateAuditService;
use Illuminate\Console\Command;
use Throwable;

/** Inspect ONE exact PT/request. No auto-repair, update, GP/GL, or migration. */
final class ErpPdFlowV2I11Hf03GateAuditCommand extends Command
{
    protected $signature = 'erp-pd:v2-i11-hf03-final-audit
        {--company= : Wajib kode PT BKJB/MDMF/APB}
        {--request= : Wajib ULID/nomor request exact}
        {--strict : Exit 2 bila belum siap final reviewer}
        {--json : Cetak hasil JSON}';

    protected $description = 'READ ONLY preflight SESUAI/KURANG/LEBIH, PO/AP, pajak, dokumen, bank, dan status final.';

    public function handle(ErpPdFlowV2I11Hf03GateAuditService $service): int
    {
        try {
            $data = $service->cli((string) $this->option('company'), (string) $this->option('request'));
        } catch (Throwable $error) {
            $data = ['contract' => ErpPdFlowV2I11Hf03GateAuditService::CONTRACT,
                'mode' => 'READ_ONLY', 'status' => 'SAFE_STOP',
                'error_type' => get_class($error), 'database_writes' => 0,
                'gp_drafts_created' => 0, 'gl_writes' => 0,
                'next_step' => 'Verifikasi PT/ULID tepat serta migrasi I09/I10/I11/I13. Tanpa auto-repair.'];
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->line($json === false ? '{"status":"JSON_ENCODING_FAILED","database_writes":0}' : $json);
        if (($data['status'] ?? '') === 'SAFE_STOP') return self::FAILURE;
        return $this->option('strict') && ($data['status'] ?? '') !== 'FINAL_REVIEW_READY'
            ? 2 : self::SUCCESS;
    }
}
