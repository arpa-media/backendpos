<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PurchasingV2\ErpPdFlowV2I11Hf03GateAuditService;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Read only: no automatic I09 recovery, no user impersonation, no ledger writes. */
final class ErpPdFlowV2I11Hf05RecoveryAuditCommand extends Command
{
    protected $signature = 'erp-pd:v2-i11-hf05-recovery-audit
        {--company= : Exact company code (BKJB/MDMF/APB)}
        {--request= : Exact request ULID}
        {--json : Output JSON}';

    protected $description = 'Read-only readiness for explicit I09 post-tax approval recovery.';

    public function handle(ErpPdFlowV2I11Hf03GateAuditService $gates): int
    {
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            $id = trim((string) $this->option('request'));
            if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)
                || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $id) !== 1) {
                throw new DomainException('Wajib --company BKJB/MDMF/APB dan --request ULID 26 karakter yang tepat.');
            }
            $base = $gates->cli($company, $id);
            $requestId = (string) $base['request_id'];
            $existing = DB::table('pur_v2_i09_reviewer_snapshots')->where('request_id', $requestId)->exists();
            $tax = DB::table('pur_v2_tax_reviews')->where('request_id', $requestId)->first();
            $task = $tax && $tax->current_approval_task_id
                ? DB::table('pur_v2_approval_tasks')->where('id', $tax->current_approval_task_id)->first() : null;
            $ready = !$existing && ($base['blocking_codes'] ?? []) === ['I09_ALIGNED']
                && $tax && (string) $tax->status === 'APPROVED'
                && $task && (string) $task->status === 'APPROVED';
            $result = [
                'contract' => 'ERP-PD-FLOW-V2-I11-HF05',
                'mode' => 'READ_ONLY',
                'status' => $ready ? 'SOURCE_ELIGIBLE_USER_MATRIX_PENDING' : 'REVIEW_REQUIRED',
                'company_code' => $company,
                'request_id' => $requestId,
                'request_number' => $base['request_number'],
                'request_status' => $base['request_status'],
                'classification' => $base['classification'],
                'i09_snapshot_exists' => $existing,
                'i13_approved' => $tax && (string) $tax->status === 'APPROVED',
                'tax_task_approved' => $task && (string) $task->status === 'APPROVED',
                'i11_blocking_codes' => $base['blocking_codes'],
                'authorized_reviewer_http_verified' => false,
                'database_writes' => 0, 'gp_drafts_created' => 0, 'gl_writes' => 0,
                'next_step' => $ready
                    ? 'Finance Reviewer I13 yang sama: buka I11-HF03 Gate Panel untuk konfirmasi item dan attestation eksplisit.'
                    : 'Periksa I11-HF03/approval I13 dan snapshot I09; jangan melakukan backfill otomatis.',
            ];
            $this->line($this->option('json')
                ? json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : $result['status']);
            return $ready ? self::SUCCESS : self::FAILURE;
        } catch (DomainException $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        }
    }
}
