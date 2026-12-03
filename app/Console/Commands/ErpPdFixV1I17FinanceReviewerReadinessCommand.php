<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2FinanceReviewerService;
use App\Services\PurchasingV2\FundRequestV2MatrixAccessService;
use App\Services\PurchasingV2\FundRequestV2V6I05HandoffService;
use App\Services\PurchasingV2\FundRequestV2V7I07FinanceProofService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * I17: exact user + PRv2 read-only Finance Reviewer decision-gate probe.
 * Does not make an approval decision, grant a permission or alter task/event.
 * A CLI result is diagnostic only; HTTP auth/SoD negative tests are still required.
 */
final class ErpPdFixV1I17FinanceReviewerReadinessCommand extends Command
{
    protected $signature = 'erp-pd:i17-finance-reviewer-readiness
        {--login= : Existing username/NISJ of Finance Reviewer}
        {--request= : Exact PRv2 ULID to inspect}
        {--strict : Nonzero exit unless document is decision-ready}';

    protected $description = 'I17 read-only Finance Reviewer Matrix/Spatie, task, handoff and UI can_decide parity audit';

    private const TABLES = [
        'users', 'access_roles', 'access_levels', 'user_access_assignments',
        'permissions', 'model_has_permissions', 'model_has_roles', 'roles',
        'pur_v2_requests', 'pur_v2_approval_tasks', 'pur_v2_request_events',
        'pur_v2_request_attachments', 'pur_v2_finance_reviews',
    ];

    public function handle(): int
    {
        $login = trim((string) $this->option('login'));
        $requestId = trim((string) $this->option('request'));
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $login) !== 1
            || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $requestId) !== 1) {
            $this->error('SAFE STOP: --login=username/NISJ dan --request=PRv2_ULID wajib valid.');
            return self::FAILURE;
        }
        try {
            if ((bool) config('permission.teams', false)
                || !array_key_exists('web', (array) config('auth.guards', []))) {
                throw new \RuntimeException('Unsupported Spatie guard/teams configuration.');
            }
            $missing = array_values(array_filter(self::TABLES, static fn (string $table): bool => !Schema::hasTable($table)));
            if ($missing !== []) {
                $this->line(json_encode(['contract' => 'ERP-PD-FIX-V1-I17', 'mode' => 'READ_ONLY',
                    'status' => 'SCHEMA_BLOCKED', 'missing_tables' => $missing, 'database_writes' => 0], JSON_PRETTY_PRINT));
                return self::FAILURE;
            }
            $matches = User::query()->where(static fn ($q) => $q->where('username', $login)->orWhere('nisj', $login))
                ->limit(2)->get();
            if ($matches->count() !== 1) throw new \RuntimeException('Login must resolve exactly one account.');
            /** @var User $actor */
            $actor = $matches->first();
            $doc = FundRequestV2::query()->whereKey($requestId)->first();
            if (!$doc) throw new \RuntimeException('PRv2 not found.');

            $actorId = (string) $actor->getKey();
            $assignment = DB::table('user_access_assignments as ua')
                ->join('access_roles as ar', 'ar.id', '=', 'ua.access_role_id')
                ->leftJoin('access_levels as al', 'al.id', '=', 'ua.access_level_id')
                ->where('ua.user_id', $actorId)->limit(2)
                ->get(['ar.code as role', 'ar.is_active as role_active',
                    'al.code as level', 'al.is_active as level_active']);
            $identity = $assignment->count() === 1 ? $assignment->first() : null;
            $role = strtoupper((string) ($identity->role ?? 'UNKNOWN'));
            $level = strtoupper((string) ($identity->level ?? 'NONE'));
            $active = (bool) $actor->is_active && (bool) ($identity->role_active ?? false)
                && (bool) ($identity->level_active ?? false);

            $processName = 'purchasing_v2.approval.finance_reviewer.process';
            $viewName = 'purchasing_v2.approval.finance_reviewer.view';
            $webView = (bool) $actor->can($viewName);
            $webProcess = (bool) $actor->can($processName);
            $foreignPivots = DB::table('model_has_roles as mh')
                ->join('roles as sr', 'sr.id', '=', 'mh.role_id')
                ->where('mh.model_type', $actor->getMorphClass())->where('mh.model_id', $actorId)
                ->where('sr.guard_name', '<>', 'web')->count();
            $matrix = app(FundRequestV2MatrixAccessService::class);
            $matrixView = $this->tryGate(static fn () => $matrix->assertCanView($doc, $actor));
            $matrixProcess = $this->tryGate(static fn () => $matrix->authorize($doc, 'REVIEWER_APPROVE', $actorId));

            $handoff = $this->tryProof(static fn () => app(FundRequestV2V6I05HandoffService::class)
                ->inspect($doc, $actorId));
            $financeProof = $this->tryProof(static fn () => app(FundRequestV2V7I07FinanceProofService::class)
                ->inspect($doc, 'FINANCE_REVIEW', $actorId));

            $taskQuery = $doc->approvalTasks()->where('step_code', 'FINANCE_REVIEW')->where('status', 'PENDING');
            $pendingCount = $taskQuery->count();
            $pending = $pendingCount === 1 ? $taskQuery->first(['id', 'assigned_role', 'assigned_access_level', 'assigned_user_id']) : null;
            $taskEligible = $pending !== null && (string) $pending->assigned_role === 'FINANCE'
                && (string) $pending->assigned_access_level === 'REVIEWER'
                && ($pending->assigned_user_id === null || (string) $pending->assigned_user_id === $actorId);

            $detail = ['available' => false, 'can_decide' => false, 'pending_task_present' => false,
                'funding_accounts_count' => null, 'error_class' => null];
            try {
                $result = app(FundRequestV2FinanceReviewerService::class)->show($actor, $requestId);
                $detail = [
                    'available' => true,
                    'can_decide' => (bool) ($result['can_decide'] ?? false),
                    'pending_task_present' => !empty($result['pending_task']['id']),
                    'funding_accounts_count' => count((array) ($result['funding_accounts'] ?? [])),
                    'error_class' => null,
                ];
            } catch (Throwable $error) {
                $detail['error_class'] = class_basename($error);
            }

            $routeReady = Route::has('purchasing-v2.i07.show') && Route::has('purchasing-v2.i07.decision');
            $enabled = config('purchasing_v2_i07.finance_review_enabled') === true;
            $conditions = [
                'ACTOR_INACTIVE_OR_ASSIGNMENT_MISSING' => !$active,
                'ACTOR_ROLE_LEVEL_MISMATCH' => $role !== 'FINANCE' || $level !== 'REVIEWER',
                'PROCESS_PERMISSION_NOT_EFFECTIVE' => !$webProcess,
                'VIEW_PERMISSION_NOT_EFFECTIVE' => !$webView,
                'RECORD_VIEW_DENIED' => !$matrixView['allowed'],
                'RECORD_PROCESS_DENIED' => !$matrixProcess['allowed'],
                'WRONG_DOCUMENT_MODE_OR_STATUS' => (string) $doc->mode !== 'PENGAJUAN'
                    || (string) $doc->status !== 'FINANCE_REVIEW',
                'HANDOFF_V6_NOT_READY' => !($handoff['ready'] ?? false),
                'FINANCE_PROOF_V7_NOT_READY' => !($financeProof['ready'] ?? false),
                'PENDING_TASK_NOT_EXACTLY_ONE' => $pendingCount !== 1,
                'TASK_NOT_ASSIGNED_TO_THIS_REVIEWER' => !$taskEligible,
                'FINANCE_REVIEW_FEATURE_DISABLED' => !$enabled,
                'FINANCE_I07_ROUTE_MISSING' => !$routeReady,
                'DETAIL_HTTP_EQUIVALENT_DENIED' => !$detail['available'],
                'DETAIL_CAN_DECIDE_FALSE' => !$detail['can_decide'],
                'DETAIL_PENDING_TASK_ABSENT' => !$detail['pending_task_present'],
            ];
            $blockers = array_keys(array_filter($conditions));
            $ready = $blockers === [];
            $guidance = [
                'ACTOR_ROLE_LEVEL_MISMATCH' => 'User Management: Access Role FINANCE, Access Level REVIEWER.',
                'VIEW_PERMISSION_NOT_EFFECTIVE' => 'Checklist Finance Reviewer View pada Access Matrix lalu rekonsiliasi hanya melalui User Management.',
                'PROCESS_PERMISSION_NOT_EFFECTIVE' => 'Checklist Finance Reviewer Process pada Access Matrix; audit I02 Matrix/Spatie parity dan relogin.',
                'RECORD_VIEW_DENIED' => 'Audit dokumen-per-dokumen: Matrix View, SoD, PT/outlet scope.',
                'RECORD_PROCESS_DENIED' => 'Audit Process, FINANCE/REVIEWER, SoD dan PT; tidak memberi akses berdasarkan label role saja.',
                'HANDOFF_V6_NOT_READY' => 'Jalankan I11 untuk PR sama; lihat task/event Executive atau GA aktif.',
                'FINANCE_PROOF_V7_NOT_READY' => 'Jalankan I11 untuk PR sama; periksa satu task pending dan event audit.',
                'PENDING_TASK_NOT_EXACTLY_ONE' => 'Audit task FINANCE_REVIEW: wajib tepat satu PENDING pada siklus aktif.',
                'TASK_NOT_ASSIGNED_TO_THIS_REVIEWER' => 'Audit assignment task, role/level dan assigned_user_id melalui workflow resmi.',
                'FINANCE_REVIEW_FEATURE_DISABLED' => 'Periksa konfigurasi feature flag Finance Reviewer bersama pemilik proses.',
                'DETAIL_CAN_DECIDE_FALSE' => 'Bandingkan GET detail I07 dengan audit; jangan buka tombol secara paksa.',
            ];
            $this->line(json_encode([
                'contract' => 'ERP-PD-FIX-V1-I17', 'mode' => 'READ_ONLY',
                'status' => $ready ? 'READY_FOR_DECISION_UI' : 'READ_ONLY_CAUSES_IDENTIFIED',
                'actor_sha256' => hash('sha256', $actorId),
                'request_sha256' => hash('sha256', $requestId),
                'identity' => ['role' => $role, 'level' => $level, 'active' => $active],
                'request' => ['status' => (string) $doc->status, 'mode' => (string) $doc->mode,
                    'company_code' => (string) $doc->company_code, 'source_chamber' => (string) $doc->source_chamber,
                    'category_code' => (string) $doc->category_code,
                    'same_as_requester' => (string) $doc->requester_user_id === $actorId],
                'matrix_spatie' => [
                    'view_effective' => $webView, 'process_effective' => $webProcess,
                    'foreign_guard_role_pivot_count' => $foreignPivots,
                    'record_view_allowed' => $matrixView['allowed'],
                    'record_process_allowed' => $matrixProcess['allowed'],
                    'record_view_error_class' => $matrixView['error_class'],
                    'record_process_error_class' => $matrixProcess['error_class'],
                ],
                'feature_enabled' => $enabled, 'routes_present' => $routeReady,
                'handoff_v6' => $handoff, 'finance_proof_v7' => $financeProof,
                'task' => ['pending_count' => $pendingCount,
                    'single_task_role_level_valid' => $pending !== null
                        && (string) $pending->assigned_role === 'FINANCE'
                        && (string) $pending->assigned_access_level === 'REVIEWER',
                    'task_for_actor_or_unassigned' => $pending !== null
                        && ($pending->assigned_user_id === null || (string) $pending->assigned_user_id === $actorId)],
                'finance_reviewer_detail' => $detail,
                'blocker_codes' => $blockers,
                'primary_blocker' => $blockers[0] ?? null,
                'remediation_hints' => array_intersect_key($guidance, array_flip($blockers)),
                'button_expected' => $ready,
                'warnings' => $foreignPivots > 0
                    ? ['FOREIGN_GUARD_ROLE_PRESENT_REVIEW_I09_I18'] : [],
                'approve_needs_funding_account' => $ready && ($detail['funding_accounts_count'] ?? 0) < 1,
                'runtime_http_verified' => false, 'database_writes' => 0,
                'next_step' => $ready
                    ? 'Backend indicates the modal decision form is eligible. Rebuild/reload I14 UI and compare GET detail can_decide; still test HTTP/SoD.'
                    : 'Review blocker_codes. Fix only via Access Matrix/User Management or evidence-backed task/handoff repair; never force-enable Approve or edit pivots/tasks manually.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return $this->option('strict') && !$ready ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('ERP-PD-FIX-V1-I17 SAFE STOP: '.class_basename($error).'. Read-only; periksa konfigurasi dan dokumen.');
            return self::FAILURE;
        }
    }

    /** @return array{allowed:bool,error_class:?string} */
    private function tryGate(callable $check): array
    {
        try { $check(); return ['allowed' => true, 'error_class' => null]; }
        catch (Throwable $error) { return ['allowed' => false, 'error_class' => class_basename($error)]; }
    }

    /** @return array{ready:bool,path:string,reason:string} */
    private function tryProof(callable $check): array
    {
        try { return $check(); }
        catch (Throwable $error) { return ['ready' => false, 'path' => '',
            'reason' => 'INSPECTION_EXCEPTION_'.class_basename($error)]; }
    }
}
