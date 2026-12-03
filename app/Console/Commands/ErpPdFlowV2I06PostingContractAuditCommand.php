<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpPdFixV1\ErpPdFlowV2I06PostingContractAuditService;
use Illuminate\Console\Command;
use Throwable;

/** Cannot mutate policy, migrations, master CoA, GP or GL: no --apply action. */
final class ErpPdFlowV2I06PostingContractAuditCommand extends Command
{
    protected $signature = 'erp-pd:v2-i06-contract-audit
        {--company= : Wajib satu PT BKJB/MDMF/APB}
        {--request= : Wajib satu ULID PRv2; bukan scan database luas}
        {--strict : Exit 2 jika perlu review atau policy belum approved}
        {--json : Output JSON; selalu JSON}';

    protected $description = 'READ ONLY: bandingkan simulasi jurnal I14 advance vs PO accrual dan SAFE STOP migration/GP.';

    public function handle(ErpPdFlowV2I06PostingContractAuditService $service): int
    {
        try {
            $result = $service->audit((string) $this->option('company'), (string) $this->option('request'));
        } catch (Throwable $error) {
            // Deliberately do not expose SQL, file paths, bank data, or raw exception messages.
            $result = [
                'contract' => ErpPdFlowV2I06PostingContractAuditService::CONTRACT,
                'mode' => 'READ_ONLY', 'status' => 'SAFE_STOP',
                'error_type' => get_class($error), 'database_writes' => 0,
                'runtime_http_verified' => false,
                'next_step' => 'Periksa schema/ID/PT dan audit I24/I27; jangan melakukan posting ledger.',
            ];
        }
        $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->line($json === false ? '{"contract":"ERP-PD-FLOW-V2-I06","status":"JSON_ERROR","database_writes":0}' : $json);
        $status = (string) ($result['status'] ?? 'SAFE_STOP');
        return $status === 'SAFE_STOP' || $status === 'BLOCKED_SCHEMA'
            || ((bool) $this->option('strict') && $status !== 'APPROVED_READY') ? 2 : 0;
    }
}
