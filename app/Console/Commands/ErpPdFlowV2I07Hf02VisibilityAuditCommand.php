<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpPdFixV1\ErpPdFlowV2I07Hf02VisibilityAuditService;
use Illuminate\Console\Command;
use Throwable;

/** Read-only diagnostics: no --apply, no GP/GL stage, no permission mutations. */
final class ErpPdFlowV2I07Hf02VisibilityAuditCommand extends Command
{
    protected $signature = 'erp-pd:v2-i07-visibility-audit
        {--company= : PT BKJB, MDMF, atau APB}
        {--request= : Satu ULID/nomor PRv2 exact}
        {--username= : Username akun yang digunakan pada browser, opsional}
        {--strict : Exit 2 bila source/scope tidak eligible}
        {--json : Format JSON; output selalu JSON}';

    protected $description = 'READ ONLY: jelaskan filter I25/UI I07 yang menyembunyikan PO termasuk corporate/outlet scope.';

    public function handle(ErpPdFlowV2I07Hf02VisibilityAuditService $service): int
    {
        try {
            $username = $this->option('username');
            $data = $service->audit(
                (string) $this->option('company'),
                (string) $this->option('request'),
                is_string($username) && $username !== '' ? $username : null,
            );
        } catch (Throwable $error) {
            $data = [
                'contract' => ErpPdFlowV2I07Hf02VisibilityAuditService::CONTRACT,
                'mode' => 'READ_ONLY',
                'status' => 'SAFE_STOP',
                'error_type' => get_class($error),
                'database_writes' => 0,
                'gp_drafts_created' => 0,
                'runtime_http_verified' => false,
                'next_step' => 'Periksa schema I25, identitas user, dan PT/request. Jangan melakukan write/GL posting dari CLI.',
            ];
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->line($json === false ? '{"contract":"ERP-PD-FLOW-V2-I07-HF02","status":"JSON_ERROR","database_writes":0}' : $json);
        return ($data['status'] ?? 'SAFE_STOP') === 'SAFE_STOP'
            || ((bool) $this->option('strict') && ($data['status'] ?? '') !== 'SOURCE_AND_SCOPE_ELIGIBLE_HTTP_PENDING') ? 2 : 0;
    }
}
