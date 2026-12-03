<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2MatrixAccessService;
use App\Services\PurchasingV2\FundRequestV2V6I05HandoffService;
use App\Services\PurchasingV2\FundRequestV2V7I03DataScopeService;
use App\Services\PurchasingV2\FundRequestV2V7I07FinanceProofService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * I05 operator diagnosis for exactly one live PRv2 and one reviewer.
 * No inserts, updates, deletes, login/token minting, or replay of decisions.
 */
final class ErpPdFixV1I05HandoffAuditCommand extends Command
{
    protected $signature = 'erp-pd:i05-handoff-audit
        {--request= : Exact PRv2 request number or ULID}
        {--login= : Exact Finance Reviewer username or NISJ}
        {--strict : Exit nonzero unless the request is actionable for the reviewer}';

    protected $description = 'I05 read-only Executive/GA -> Finance Reviewer status, task, event, Matrix and scope trace';

    public function handle(
        FundRequestV2MatrixAccessService $access,
        FundRequestV2V7I03DataScopeService $scope,
        FundRequestV2V6I05HandoffService $handoff,
        FundRequestV2V7I07FinanceProofService $proof,
    ): int {
        try {
            $identifier = trim((string) $this->option('request'));
            $login = trim((string) $this->option('login'));
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\/-]{2,127}$/D', $identifier)
                || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $login)) {
                throw new RuntimeException('Exact --request=<number-or-id> and --login=<username-or-NISJ> required.');
            }
            if ((bool) config('permission.teams', false)
                || !array_key_exists('web', (array) config('auth.guards', []))) {
                throw new RuntimeException('Canonical Spatie web guard and teams=false required.');
            }
            foreach (['users', 'pur_v2_requests', 'pur_v2_request_events', 'pur_v2_approval_tasks',
                'user_access_assignments', 'access_roles', 'access_levels', 'access_menus', 'access_portals',
                'access_role_menu_permissions', 'access_role_portal_permissions', 'finance_companies'] as $tableName) {
                if (!Schema::hasTable($tableName)) throw new RuntimeException('Missing table: '.$tableName);
            }
            $documents = FundRequestV2::query()
                ->where(static fn ($q) => $q->where('request_number', $identifier)->orWhere('id', $identifier))
                ->limit(2)->get();
            if ($documents->count() !== 1) throw new RuntimeException('Expected exactly one PRv2 document; found '.$documents->count().'.');
            $users = User::query()->where(static fn ($q) => $q->where('username', $login)->orWhere('nisj', $login))
                ->limit(2)->get();
            if ($users->count() !== 1) throw new RuntimeException('Expected exactly one reviewer account; found '.$users->count().'.');
            /** @var FundRequestV2 $doc */
            $doc = $documents->first();
            /** @var User $actor */
            $actor = $users->first();
            // Load the COMPLETE evidence graph, including historical tasks.
            // Never filter to current step before validating active-cycle proof.
            $doc->load([
                'approvalTasks' => static fn ($q) => $q->orderBy('created_at')->orderBy('id'),
                'events' => static fn ($q) => $q->orderBy('sequence_no'),
            ]);
            $identity = $scope->identity($actor);
            $scopePermits = $scope->permits($actor, $doc);
            $hasView = $actor->can('purchasing_v2.approval.finance_reviewer.view');
            $hasProcess = $actor->can('purchasing_v2.approval.finance_reviewer.process');
            $visible = false;
            $visibleReason = '';
            try {
                $access->assertCanViewFinanceReviewerDocument($doc, $actor);
                $visible = true;
            } catch (AuthorizationException|\DomainException $exception) {
                $visibleReason = $exception->getMessage();
            }
            $canProcess = false;
            $processReason = '';
            if ($visible && $hasProcess) {
                try {
                    $access->authorize($doc, 'REVIEWER_APPROVE', (string) $actor->getKey());
                    $canProcess = true;
                } catch (AuthorizationException|\DomainException $exception) {
                    $processReason = $exception->getMessage();
                }
            } elseif (!$hasProcess) {
                $processReason = 'Missing direct/effective Process grant or role-level mapping.';
            }

            $handoffResult = $handoff->inspect($doc, (string) $actor->getKey());
            $proofResult = $proof->inspect($doc, 'FINANCE_REVIEW', (string) $actor->getKey());
            $taskRows = $doc->approvalTasks->map(static fn ($task): array => [
                'id' => (string) $task->getKey(), 'step' => (string) $task->step_code,
                'round' => (int) $task->round_no, 'status' => (string) $task->status,
                'decision' => (string) ($task->decision ?? ''),
                'assigned_role' => (string) ($task->assigned_role ?? ''),
                'assigned_level' => (string) ($task->assigned_access_level ?? ''),
                'actor_assigned' => $task->assigned_user_id !== null,
                'company_match' => (string) (($task->metadata ?? [])['company_code'] ?? '') === (string) $doc->company_code,
                'chamber_match' => (string) (($task->metadata ?? [])['source_chamber'] ?? '') === (string) $doc->source_chamber,
            ])->all();
            $eventRows = $doc->events->map(static fn ($event): array => [
                'sequence' => (int) $event->sequence_no, 'action' => (string) $event->action_code,
                'from' => (string) ($event->from_status ?? ''), 'to' => (string) ($event->to_status ?? ''),
                'id' => (string) $event->getKey(),
            ])->all();

            $eligibleStage = (string) $doc->mode === 'PENGAJUAN' && (string) $doc->status === 'FINANCE_REVIEW';
            $ready = $eligibleStage && $visible && $canProcess
                && $handoffResult['ready'] && $proofResult['ready'];
            $blockers = [];
            if (!$eligibleStage) $blockers[] = 'Document is not PENGAJUAN/FINANCE_REVIEW; inspect current route/status.';
            if (!$visible) $blockers[] = 'Reviewer View/Matrix/scope: '.$visibleReason;
            if (!$canProcess) $blockers[] = 'Reviewer Process: '.$processReason;
            if (!$handoffResult['ready']) $blockers[] = 'V6 handoff: '.$handoffResult['reason'];
            if (!$proofResult['ready']) $blockers[] = 'V7 finance evidence: '.$proofResult['reason'];
            $report = [
                'contract' => 'ERP-PD-FIX-V1-I05', 'mode' => 'READ_ONLY',
                'status' => $ready ? 'READY_FOR_REVIEW' : 'HANDOFF_OR_ACCESS_REVIEW_REQUIRED',
                'request_number' => (string) $doc->request_number,
                'request_id_sha256' => hash('sha256', (string) $doc->getKey()),
                'reviewer_user_sha256' => hash('sha256', (string) $actor->getKey()),
                'request' => [
                    'mode' => (string) $doc->mode, 'status' => (string) $doc->status,
                    'category' => (string) $doc->category_code, 'company' => (string) $doc->company_code,
                    'source_chamber' => (string) $doc->source_chamber,
                    'approval_chamber' => (string) $doc->approval_chamber,
                    'lock_version' => (int) $doc->lock_version,
                    'ga_required' => in_array((string) $doc->category_code, ['ASSET', 'SERVICE'], true),
                ],
                'reviewer' => [
                    'role' => $identity['role'], 'level' => $identity['level'], 'active' => $identity['active'],
                    'pt_scope_permits' => $scopePermits, 'spatie_view' => $hasView,
                    'spatie_process' => $hasProcess, 'matrix_and_scope_view' => $visible,
                    'matrix_and_scope_process' => $canProcess,
                ],
                'tasks' => $taskRows, 'events' => $eventRows,
                'handoff_v6' => $handoffResult, 'finance_evidence_v7' => $proofResult,
                'blockers' => $blockers,
                'next_step' => $ready ? 'Verify reviewer HTTP GET queue/detail, then one approved decision in staging.'
                    : 'Review only failing gate(s). Never fabricate status, events, tasks or Process grants to force an item into queue.',
                'database_writes' => 0, 'runtime_http_verified' => false,
            ];
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return !$ready && (bool) $this->option('strict') ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('ERP-PD-FIX-V1-I05 READ-ONLY SAFE STOP: '.$exception->getMessage());
            return self::FAILURE;
        }
    }
}
