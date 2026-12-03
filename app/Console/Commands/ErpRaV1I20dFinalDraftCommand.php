<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpRaV1\ErpRaV1I20dFinalDraftService;
use Illuminate\Console\Command;
use Throwable;

/** Operator CLI: inspect old completion/payout safely before staging one request. */
final class ErpRaV1I20dFinalDraftCommand extends Command
{
    protected $signature = 'erp-ra:i20d-final-drafts
        {--company= : BKJB / MDMF}
        {--request= : Exact request ULID}
        {--mode=PURCHASE : PURCHASE / REIMBURSE_ACCRUAL / REIMBURSE_PAYMENT}
        {--apply : Stage missing GP DRAFT legs for this one request}
        {--ack= : Exact I20D_DRAFT_ONLY acknowledgement}
        {--json : JSON report}';

    protected $description = 'Preview I12 tax/variance/prepayment reconciliation and Reimburse GP DRAFT.';

    public function handle(ErpRaV1I20dFinalDraftService $service): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $id = strtoupper(trim((string) $this->option('request')));
        $mode = strtoupper(trim((string) $this->option('mode')));
        $apply = (bool) $this->option('apply');
        $result = ['contract' => 'ERP-RA-V1-I20D', 'mode' => $mode,
            'company_code' => $company, 'request_id' => $id,
            'operation' => $apply ? 'EXPLICIT_DRAFT_ONLY' : 'READ_ONLY',
            'database_writes' => 0, 'auto_post_gl' => false, 'gl_posted' => false,
            'gate' => 'NO_GO_I20F_GL_PARITY', 'runtime_http_verified' => false];
        if ($apply && (string) $this->option('ack') !== 'I20D_DRAFT_ONLY') {
            $result['status'] = 'ACK_REQUIRED';
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::FAILURE;
        }
        try {
            $outcome = $apply ? $service->stage($company, $id, $mode, null)
                : $service->preview($company, $id, $mode);
            $result = array_merge($result, $outcome);
            $result['database_writes'] = ($apply && ($outcome['status'] ?? '') === 'DRAFT_CREATED')
                ? 'GP_DRAFTS_AND_LINEAGE_ONLY' : 0;
            $result['next_step'] = 'Review General Posting. POST tetap ditahan sampai validasi GL parity I20-F.';
        } catch (Throwable $error) {
            $result['status'] = 'SAFE_STOP';
            $result['error'] = $error->getMessage();
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::FAILURE;
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return self::SUCCESS;
    }
}
