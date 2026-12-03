<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpRaV1\ErpRaV1I20cFundReleasedDraftService;
use Illuminate\Console\Command;
use Throwable;

/** Read-only by default; single historical PR needs an explicit operator acknowledgement. */
final class ErpRaV1I20cFundReleaseCommand extends Command
{
    protected $signature = 'erp-ra:i20c-fund-release
        {--company= : BKJB / MDMF}
        {--request= : Exact purchasing request ULID}
        {--historical : Preview an existing released transfer without modifying it}
        {--apply : Stage at most one transfer GP DRAFT; never POST GL}
        {--ack= : Exact I20C_DRAFT_ONLY acknowledgement}
        {--json : Pretty JSON response}';

    protected $description = 'I20-C Treasury proof, canonical BANK CoA and one transfer GP DRAFT preflight.';

    public function handle(ErpRaV1I20cFundReleasedDraftService $service): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $requestId = strtoupper(trim((string) $this->option('request')));
        $historical = (bool) $this->option('historical');
        $apply = (bool) $this->option('apply');
        $result = [
            'contract' => 'ERP-RA-V1-I20C', 'company_code' => $company,
            'request_id' => $requestId,
            'mode' => $apply ? 'EXPLICIT_DRAFT_ONLY' : 'READ_ONLY_PREVIEW',
            'database_writes' => 0, 'auto_post_gl' => false, 'gl_posted' => false,
            'runtime_http_verified' => false, 'gate' => 'NO_GO_I20D',
        ];
        if ($apply && (string) $this->option('ack') !== 'I20C_DRAFT_ONLY') {
            $result['status'] = 'ACK_REQUIRED';
            $result['next_step'] = 'Gunakan --ack=I20C_DRAFT_ONLY setelah validasi Finance.';
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::FAILURE;
        }
        try {
            if ($apply) {
                $stage = $service->stage($company, $requestId, null, $historical);
                $result['status'] = $stage['status'];
                $result['database_writes'] = $stage['status'] === 'DRAFT_CREATED'
                    ? 'ONE_GP_DRAFT_AND_LINEAGE_ONLY' : 0;
                $result['gp_drafts_created'] = $stage['gp_drafts_created'] ?? 0;
                $result['general_posting_id'] = $stage['general_posting_id'] ?? null;
                $result['leg_code'] = $stage['leg_code'] ?? null;
                $result['blockers'] = $stage['blockers'] ?? [];
            } else {
                $preview = $service->preview($company, $requestId, $historical);
                $result['status'] = $preview['status'];
                $result['source_status'] = $preview['source_status'] ?? null;
                $result['leg_code'] = $preview['leg_code'] ?? null;
                $result['amount'] = $preview['amount'] ?? null;
                $result['lines'] = $preview['lines'] ?? [];
                $result['gp_status'] = $preview['gp_status'] ?? null;
                $result['general_posting_id'] = $preview['general_posting_id'] ?? null;
                $result['ready'] = $preview['ready'];
                $result['blockers'] = $preview['blockers'];
            }
            $result['next_step'] = 'Periksa draft di General Posting. GL POST tetap ditahan sampai gate I20-D.';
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
