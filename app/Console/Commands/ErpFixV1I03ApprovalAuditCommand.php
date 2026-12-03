<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2MatrixAccessService;
use App\Services\PurchasingV2\FundRequestV2V7I05ChamberApprovalGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Read-only per-document invariant probe. It does not impersonate a user,
 * mutate tasks, call a decision endpoint, or grant any permission.
 */
final class ErpFixV1I03ApprovalAuditCommand extends Command
{
    protected $signature = 'erp-fix:i03-approval-audit
        {--actor= : Exact username or NISJ}
        {--request= : Exact Fund Request V2 ULID}
        {--strict : Fail if approval security invariants do not hold}';

    protected $description = 'I03 read-only Pengajuan Dana/Reimburse View/Process and self-approval probe';

    public function handle(FundRequestV2MatrixAccessService $matrix,
        FundRequestV2V7I05ChamberApprovalGate $chamberGate): int
    {
        try {
            $login = trim((string) $this->option('actor'));
            $requestId = trim((string) $this->option('request'));
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $login)
                || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $requestId)) {
                throw new RuntimeException('Specify exact --actor and --request=<ULID>.');
            }
            $actors = User::query()->where(static fn ($q) => $q->where('username', $login)
                ->orWhere('nisj', $login))->limit(2)->get();
            if ($actors->count() !== 1) throw new RuntimeException('Expected one unique actor.');
            $actor = $actors->first();
            $document = FundRequestV2::query()->whereKey($requestId)->first();
            if (!$document) throw new RuntimeException('Fund Request V2 not found.');
            $owner = (string) $document->requester_user_id === (string) $actor->getKey();
            $isReimburse = (string) $document->mode === 'REIMBURSE';
            $canRead = $this->allowed(static fn () => $matrix->assertCanView($document, $actor));
            $gate = $chamberGate->capabilities($actor, $document);
            $approve = $this->allowed(static fn () => $matrix->authorize(
                $document, 'EXECUTIVE_APPROVE', (string) $actor->getKey()));
            $reject = $this->allowed(static fn () => $matrix->authorize(
                $document, 'EXECUTIVE_REJECT', (string) $actor->getKey()));
            $step = $isReimburse ? 'REIMBURSE_EXECUTIVE' : 'EXECUTIVE';
            $tasks = DB::table('pur_v2_approval_tasks')->where('request_id', $document->getKey())
                ->where('step_code', $step)->where('status', 'PENDING')
                ->limit(3)->get(['id', 'assigned_user_id']);
            $pending = $tasks->count() === 1
                && ($tasks->first()->assigned_user_id === null
                    || (string) $tasks->first()->assigned_user_id === (string) $actor->getKey());
            // A POST decision has further stage/version/idempotency/lock guards.
            $actionable = !$owner && $pending && (string) $document->status === 'SUBMITTED'
                && (bool) $gate['can_process'] && $approve && $reject;
            $violations = [];
            if ($owner && ($gate['can_process'] || $approve || $reject || $actionable)) {
                $violations[] = 'SELF_APPROVAL_ELEVATION';
            }
            if (($gate['can_process'] ?? false) && !($gate['can_view'] ?? false)) {
                $violations[] = 'PROCESS_WITHOUT_VIEW';
            }
            if (($approve || $reject) && !$canRead) {
                $violations[] = 'MUTATION_WITHOUT_READ';
            }
            $report = [
                'contract' => 'ERP-FIX-V1-I03', 'mode' => 'READ_ONLY',
                'status' => $violations === [] ? 'INVARIANTS_PASS' : 'INVARIANTS_FAIL',
                'actor_sha256' => hash('sha256', (string) $actor->getKey()),
                'request_sha256' => hash('sha256', $requestId),
                'document_mode' => (string) $document->mode,
                'document_status' => (string) $document->status,
                'company_code' => (string) $document->company_code,
                'source_chamber' => (string) $document->source_chamber,
                'is_request_owner' => $owner,
                'can_read_document' => $canRead,
                'chamber_view' => (bool) $gate['can_view'],
                'chamber_process' => (bool) $gate['can_process'],
                'policy_executive_approve' => $approve,
                'policy_executive_reject' => $reject,
                'one_assigned_pending_task' => $pending,
                'may_offer_decision_button' => $actionable,
                'violations' => $violations,
                'final_post_transaction_verified' => false,
                'database_writes' => 0,
            ];
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return ($violations !== [] && (bool) $this->option('strict')) ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('ERP-FIX-V1-I03 SAFE STOP: '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function allowed(callable $check): bool
    {
        try {
            $check();
            return true;
        } catch (\Illuminate\Auth\Access\AuthorizationException|\DomainException $e) {
            return false;
        }
    }
}
