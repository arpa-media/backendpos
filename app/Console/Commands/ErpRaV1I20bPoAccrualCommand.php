<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpRaV1\ErpRaV1I20bPoAccrualDraftService;
use Illuminate\Console\Command;
use Throwable;

/** Preview by default. Historical staging is one PR per explicit operator approval. */
final class ErpRaV1I20bPoAccrualCommand extends Command
{
    protected $signature = 'erp-ra:i20b-po-accrual
        {--company= : BKJB / MDMF}
        {--request= : Exact PR ULID}
        {--historical : Inspect PO issued in earlier lifecycle states}
        {--apply : Create GP DRAFT only, no GL posting}
        {--ack= : Explicit I20B_DRAFT_ONLY acknowledgement}
        {--json : JSON result}';

    protected $description = 'I20-B preview / one-record controlled staging of PO accrual GP DRAFT.';

    public function handle(ErpRaV1I20bPoAccrualDraftService $service): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $requestId = strtoupper(trim((string) $this->option('request')));
        $historical = (bool) $this->option('historical');
        $apply = (bool) $this->option('apply');
        $result = [
            'contract' => 'ERP-RA-V1-I20B',
            'company_code' => $company, 'request_id' => $requestId,
            'mode' => $apply ? 'EXPLICIT_GP_DRAFT_ONLY' : 'READ_ONLY_PREVIEW',
            'database_writes' => 0, 'gl_posted' => false, 'auto_post_gl' => false,
            'runtime_http_verified' => false, 'gate' => 'NO_GO_POSTING',
        ];
        if ($apply && (string) $this->option('ack') !== 'I20B_DRAFT_ONLY') {
            $result['status'] = 'ACK_REQUIRED';
            $result['next_step'] = 'Gunakan --ack=I20B_DRAFT_ONLY untuk membuat satu GP DRAFT.';
            $this->printResult($result);
            return self::FAILURE;
        }
        try {
            if ($apply) {
                $stage = $service->stage($company, $requestId, null, $historical);
                $result['status'] = $stage['status'];
                $result['database_writes'] = ($stage['status'] === 'DRAFT_CREATED')
                    ? 'GP_DRAFT_AND_LINEAGE_ONLY' : 0;
                $result['gp_drafts_created'] = $stage['gp_drafts_created'] ?? 0;
                $result['general_posting_id'] = $stage['general_posting_id'] ?? null;
                $result['blockers'] = $stage['blockers'] ?? [];
                $result['next_step'] = 'Periksa General Posting; POST tetap ditahan sampai I20-D.';
            } else {
                $preview = $service->preview($company, $requestId, $historical);
                $result += [
                    'status' => $preview['status'], 'po_number' => $preview['po_number'] ?? null,
                    'source_status' => $preview['source_status'],
                    'amount' => $preview['amount'] ?? null,
                    'lines' => $preview['lines'] ?? [],
                    'ready' => $preview['ready'],
                    'blockers' => $preview['blockers'],
                    'gp_drafts_created' => 0,
                    'posting_hold' => 'I20D_RECEIPT_CUTOFF_TAX_REVIEW',
                ];
                $result['next_step'] = $historical
                    ? 'Jika semua bukti/CoA telah diperiksa, jalankan --historical --apply --ack=I20B_DRAFT_ONLY.'
                    : 'Draft otomatis pada PO baru; historical memerlukan --historical dan apply eksplisit.';
            }
        } catch (Throwable $error) {
            $result['status'] = 'SAFE_STOP';
            $result['error'] = $error->getMessage();
            $this->printResult($result);
            return self::FAILURE;
        }
        $this->printResult($result);
        return self::SUCCESS;
    }

    private function printResult(array $payload): void
    {
        $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
