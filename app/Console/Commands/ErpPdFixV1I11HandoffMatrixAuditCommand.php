<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as ExecutiveLevelPolicy;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2MatrixAccessService;
use App\Services\PurchasingV2\FundRequestV2V6I05HandoffService;
use App\Services\PurchasingV2\FundRequestV2V7I03DataScopeService;
use App\Services\PurchasingV2\FundRequestV2V7I05ChamberApprovalGate;
use App\Services\PurchasingV2\FundRequestV2V7I07FinanceProofService;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * I11: bounded, read-only evidence audit. Does not repair tasks, permissions,
 * assignment, finance balances or event history. Every result is a snapshot;
 * a browser/HTTP negative test is still mandatory for release.
 */
final class ErpPdFixV1I11HandoffMatrixAuditCommand extends Command
{
    protected $signature = 'erp-pd:i11-handoff-matrix-audit
        {--request= : Exact PRv2 ULID, optional}
        {--user= : Exact ULID of GA, Reviewer or Approver actor, optional}
        {--company= : BKJB, MDMF or APB, optional}
        {--mode=ALL : ALL, PENGAJUAN or REIMBURSE}
        {--limit=50 : Maximum documents, 1..100}
        {--strict : Return non-zero for any evidence or actor finding}';

    protected $description = 'ERP-PD-FIX I11: read-only Chamber/GA/Finance task, proof, PT scope and Matrix-Spatie gate audit';

    private const STAGES = ['SUBMITTED', 'GA_REVIEW', 'FINANCE_REVIEW', 'FINANCE_APPROVAL'];
    private const TABLES = [
        'pur_v2_requests', 'pur_v2_approval_tasks', 'pur_v2_request_events',
        'user_access_assignments', 'access_roles', 'access_levels',
        'access_portals', 'access_menus', 'access_role_portal_permissions',
        'access_role_menu_permissions', 'permissions', 'model_has_permissions',
        'model_has_roles', 'roles', 'role_has_permissions', 'finance_companies',
    ];

    public function handle(): int
    {
        // User ULIDs in this installation can be stored as lowercase strings;
        // preserving the original bytes avoids binary-collation lookup drift.
        $requestId = trim((string) $this->option('request'));
        $userId = trim((string) $this->option('user'));
        $company = strtoupper(trim((string) $this->option('company')));
        $mode = strtoupper(trim((string) $this->option('mode')));
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if (($requestId !== '' && !$this->isUlid($requestId))
            || ($userId !== '' && !$this->isUlid($userId))
            || ($company !== '' && !in_array($company, ['BKJB', 'MDMF', 'APB'], true))
            || !in_array($mode, ['ALL', 'PENGAJUAN', 'REIMBURSE'], true)
            || $limit === false || $limit < 1 || $limit > 100) {
            $this->error('Parameter tidak valid: --request/--user ULID, --company BKJB|MDMF|APB, --mode ALL|PENGAJUAN|REIMBURSE, --limit 1..100.');
            return self::FAILURE;
        }
        if ((bool) config('permission.teams', false) || !array_key_exists('web', (array) config('auth.guards', []))) {
            $this->error('SAFE STOP: Spatie harus teams=false dan web guard harus terkonfigurasi.');
            return self::FAILURE;
        }
        try {
            $missing = array_values(array_filter(self::TABLES, static fn (string $table): bool => !Schema::hasTable($table)));
            if ($missing !== []) {
                $this->line(json_encode(['contract' => 'ERP-PD-FIX-V1-I11', 'status' => 'SCHEMA_BLOCKED',
                    'missing_tables' => $missing, 'database_writes' => 0], JSON_PRETTY_PRINT));
                return self::FAILURE;
            }
            $actor = $userId !== '' ? User::query()->find($userId) : null;
            if ($userId !== '' && !$actor) {
                $this->error('Actor ULID tidak ditemukan; audit dihentikan.');
                return self::FAILURE;
            }
            $query = FundRequestV2::query();
            if ($requestId !== '') $query->whereKey($requestId);
            else $query->whereIn('status', self::STAGES);
            if ($mode !== 'ALL') $query->where('mode', $mode);
            if ($company !== '') $query->where('company_code', $company);
            $documents = $query->orderByDesc('status_changed_at')->orderByDesc('id')
                ->limit($limit + 1)->get();
            $truncated = $documents->count() > $limit;
            $items = [];
            $summary = ['READY' => 0, 'DATA_BLOCKED' => 0, 'ACTOR_BLOCKED' => 0, 'SKIPPED' => 0];
            foreach ($documents->take($limit) as $doc) {
                try {
                    $row = $this->inspectDocument($doc, $actor);
                } catch (Throwable $error) {
                    // Never echo SQL, tokens, personal records or exception text.
                    $row = ['request_id' => (string) $doc->getKey(), 'mode' => (string) $doc->mode,
                        'status' => (string) $doc->status, 'result' => 'DATA_BLOCKED',
                        'reason' => 'INSPECTION_EXCEPTION_'.class_basename($error)];
                }
                $summary[$row['result']]++;
                $items[] = $row;
            }
            $routes = $this->routes();
            $routeBroken = count($routes['issues']) > 0;
            $findings = $summary['DATA_BLOCKED'] + $summary['ACTOR_BLOCKED'];
            $status = $routeBroken ? 'ROUTE_BLOCKED' : ($findings > 0 ? 'FINDINGS_REVIEW_REQUIRED'
                : ($items === [] ? 'NO_MATCHING_DOCUMENTS' : 'READ_ONLY_AUDIT_COMPLETE'));
            $this->line(json_encode([
                'contract' => 'ERP-PD-FIX-V1-I11',
                'mode' => 'READ_ONLY', 'status' => $status,
                'filters' => ['request' => $requestId ?: null, 'user' => $userId ?: null,
                    'company' => $company ?: null, 'mode' => $mode, 'limit' => $limit],
                'source_contract' => [
                    'ga_required_categories' => ['ASSET', 'SERVICE'],
                    'non_ga_route' => 'EXECUTIVE_APPROVE > ROUTE_TO_FINANCE > FINANCE_REVIEW',
                    'ga_route' => 'EXECUTIVE_APPROVE > ROUTE_TO_GA > GA_SUBMIT > FINANCE_REVIEW',
                    'finance_after_review' => 'REVIEWER_APPROVE > FINANCE_APPROVAL',
                    'finance_approver_role_level' => 'FINANCE/APPROVER',
                    'ga_actor_context_roles_in_current_backend' => ['GA', 'GENERAL_AFFAIR'],
                    'ga_executive_level_mismatch_risk' => 'EXECUTIVE/GA is not recognized as GA in current decision policy',
                    'server_pt_source' => 'FundRequestV2V7I03DataScopeService::scopeForActor via V17NavigationContextResolver HR scope (NOT Pinia)',
                    'authorization' => 'Access Matrix intersection with Spatie; task + proof + per-record PT and SoD',
                ],
                'feature_flags' => [
                    'executive' => config('purchasing_v2_i06.executive_decisions_enabled'),
                    'ga' => config('purchasing_v2_i15.ga_enabled'),
                    'finance_reviewer' => config('purchasing_v2_i07.finance_review_enabled'),
                    'finance_approver' => config('purchasing_v2_i08.finance_approver_enabled'),
                    'reimburse' => config('purchasing_v2_i16.enabled'),
                ],
                'routes' => $routes, 'summary' => $summary,
                'sample_truncated' => $truncated, 'items' => $items,
                'runtime_http_verified' => false, 'database_writes' => 0,
                'next_step' => 'Review per-document proof, task, Matrix View/Edit, Spatie, exact PT scope and actor roles. Do not manually edit task/event/Spatie pivots.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return $routeBroken || ($this->option('strict') && $findings > 0) ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('READ_ONLY_AUDIT_ERROR_'.class_basename($error).' (lihat laravel.log; tidak ada data yang ditulis).');
            return self::FAILURE;
        }
    }

    private function inspectDocument(FundRequestV2 $doc, ?User $actor): array
    {
        $stage = (string) $doc->status;
        $mode = (string) $doc->mode;
        $ga = in_array((string) $doc->category_code, ['ASSET', 'SERVICE'], true);
        $step = match ($stage) {
            'SUBMITTED' => $mode === 'REIMBURSE' ? 'REIMBURSE_EXECUTIVE' : 'EXECUTIVE',
            'GA_REVIEW' => $mode === 'REIMBURSE' ? 'REIMBURSE_GA' : 'GA',
            'FINANCE_REVIEW' => $mode === 'REIMBURSE' ? 'REIMBURSE_FINANCE_REVIEW' : 'FINANCE_REVIEW',
            'FINANCE_APPROVAL' => $mode === 'REIMBURSE' ? 'REIMBURSE_FINANCE_APPROVAL' : 'FINANCE_APPROVAL',
            default => '',
        };
        $expectedRole = match ($stage) {
            'SUBMITTED' => 'EXECUTIVE', 'GA_REVIEW' => 'GENERAL_AFFAIR', default => 'FINANCE',
        };
        $expectedLevel = match ($stage) {
            'FINANCE_REVIEW' => 'REVIEWER', 'FINANCE_APPROVAL' => 'APPROVER', default => null,
        };
        $taskRows = $step === '' ? collect() : $doc->approvalTasks()->where('step_code', $step)
            ->where('status', 'PENDING')->limit(3)->get();
        $task = $taskRows->count() === 1 ? $taskRows->first() : null;
        $taskValid = $task !== null && (string) $task->assigned_role === $expectedRole
            && ($expectedLevel === null || (string) $task->assigned_access_level === $expectedLevel);
        $shapeValid = in_array($mode, ['PENGAJUAN', 'REIMBURSE'], true)
            && in_array((string) $doc->company_code, ['BKJB', 'MDMF', 'APB'], true)
            && !($stage === 'GA_REVIEW' && !$ga);
        $stageFeature = match ($stage) {
            'SUBMITTED' => 'purchasing_v2_i06.executive_decisions_enabled',
            'GA_REVIEW' => 'purchasing_v2_i15.ga_enabled',
            'FINANCE_REVIEW' => 'purchasing_v2_i07.finance_review_enabled',
            'FINANCE_APPROVAL' => 'purchasing_v2_i08.finance_approver_enabled',
            default => null,
        };
        $featureEnabled = ($stageFeature === null || filter_var(config($stageFeature), FILTER_VALIDATE_BOOLEAN))
            && ($mode !== 'REIMBURSE' || filter_var(config('purchasing_v2_i16.enabled'), FILTER_VALIDATE_BOOLEAN));
        $proof = ['ready' => false, 'reason' => 'Out of active handoff stage', 'path' => ''];
        if (in_array($stage, ['GA_REVIEW', 'FINANCE_REVIEW', 'FINANCE_APPROVAL'], true)) {
            $proof = app(FundRequestV2V7I07FinanceProofService::class)->inspect($doc, $stage);
        } elseif ($stage === 'SUBMITTED') {
            $proof = ['ready' => $taskValid, 'reason' => $taskValid ? '' : 'Pending Executive task missing or mismatched',
                'path' => 'EXECUTIVE'];
        }
        $handoff = null;
        if ($mode === 'PENGAJUAN' && $stage === 'FINANCE_REVIEW') {
            $handoff = app(FundRequestV2V6I05HandoffService::class)->inspect($doc);
        }
        $dataReady = $shapeValid && $taskValid && $featureEnabled && (bool) ($proof['ready'] ?? false)
            && ($handoff === null || (bool) ($handoff['ready'] ?? false));
        $row = [
            'request_id' => (string) $doc->getKey(), 'request_number' => (string) $doc->request_number,
            'mode' => $mode, 'company_code' => (string) $doc->company_code,
            'source_chamber' => (string) $doc->source_chamber, 'category' => (string) $doc->category_code,
            'status' => $stage, 'ga_required' => $ga, 'expected_pending_step' => $step,
            'feature_gate_enabled' => $featureEnabled,
            'pending_task_count' => $taskRows->count(), 'task_assignment_valid' => $taskValid,
            'assigned_role' => $task ? (string) $task->assigned_role : null,
            'assigned_level' => $task ? ($task->assigned_access_level ?: null) : null,
            'task_assigned_to_user' => $task?->assigned_user_id,
            'finance_proof' => ['ready' => (bool) ($proof['ready'] ?? false),
                'path' => (string) ($proof['path'] ?? ''), 'reason' => (string) ($proof['reason'] ?? '')],
            'legacy_handoff_proof' => $handoff === null ? null : ['ready' => (bool) ($handoff['ready'] ?? false),
                'path' => (string) ($handoff['path'] ?? ''), 'reason' => (string) ($handoff['reason'] ?? '')],
            'result' => $dataReady ? 'READY' : ($step === '' ? 'SKIPPED' : 'DATA_BLOCKED'),
        ];
        if ($actor === null || $step === '') return $row;
        $row['actor'] = $this->inspectActor($doc, $actor, $stage, $task);
        if ($dataReady && !$row['actor']['can_process_this_record']) $row['result'] = 'ACTOR_BLOCKED';
        return $row;
    }

    private function inspectActor(FundRequestV2 $doc, User $actor, string $stage, $task): array
    {
        $identity = app(FundRequestV2V7I03DataScopeService::class)->identity($actor);
        $role = strtoupper(trim((string) $identity['role']));
        $level = strtoupper(trim((string) $identity['level']));
        $permissions = match ($stage) {
            'GA_REVIEW' => ['pur-v2-approval-ga', 'purchasing_v2.approval.ga.view', 'purchasing_v2.approval.ga.process'],
            'FINANCE_REVIEW' => ['pur-v2-approval-finance-reviewer', 'purchasing_v2.approval.finance_reviewer.view', 'purchasing_v2.approval.finance_reviewer.process'],
            'FINANCE_APPROVAL' => ['pur-v2-approval-finance-approver', 'purchasing_v2.approval.finance_approver.view', 'purchasing_v2.approval.finance_approver.process'],
            default => [null, null, null],
        };
        $matrix = $permissions[0] !== null ? $this->matrixEvidence($actor, ...$permissions) : null;
        $scope = app(FundRequestV2V7I03DataScopeService::class);
        $scopeInfo = $scope->scopeForActor($actor);
        $scoped = $scope->permits($actor, $doc);
        $read = false; $process = false; $failures = [];
        $expectedIdentity = match ($stage) {
            'SUBMITTED' => ($role === 'ADMIN' && $level === 'DEFAULT')
                || ($role === 'EXECUTIVE' && ExecutiveLevelPolicy::isExecutiveLevelForChamber(
                    $level, (string) $doc->source_chamber)),
            'GA_REVIEW' => in_array($role, ['GA', 'GENERAL_AFFAIR'], true),
            'FINANCE_REVIEW' => $role === 'FINANCE' && $level === 'REVIEWER',
            'FINANCE_APPROVAL' => $role === 'FINANCE' && $level === 'APPROVER',
            default => true,
        };
        try {
            app(FundRequestV2MatrixAccessService::class)->assertCanView($doc, $actor);
            $read = true;
        } catch (Throwable $error) { $failures[] = 'DOCUMENT_VIEW_DENIED'; }
        $action = match ($stage) {
            'SUBMITTED' => 'EXECUTIVE_APPROVE', 'GA_REVIEW' => 'GA_SUBMIT',
            'FINANCE_REVIEW' => 'REVIEWER_APPROVE', 'FINANCE_APPROVAL' => 'APPROVER_APPROVE',
            default => '',
        };
        if ($read && $action !== '') {
            try {
                app(FundRequestV2MatrixAccessService::class)->authorize($doc, $action, (string) $actor->getKey());
                $process = true;
            } catch (Throwable $error) { $failures[] = 'RECORD_PROCESS_DENIED'; }
        }
        if (!$expectedIdentity) $failures[] = 'ROLE_LEVEL_MISMATCH';
        // The V7 Executive gate treats ADMIN/DEFAULT specially: it still
        // needs the per-chamber grant, but no HR-assigned PT enumeration.
        $adminExecutive = $stage === 'SUBMITTED' && $role === 'ADMIN' && $level === 'DEFAULT';
        if (!$scoped && !$adminExecutive) $failures[] = 'SERVER_PT_SCOPE_DENIED';
        if ($matrix !== null && !$matrix['effective_view']) $failures[] = 'MATRIX_OR_SPATIE_VIEW_DENIED';
        if ($matrix !== null && !$matrix['effective_process']) $failures[] = 'MATRIX_OR_SPATIE_PROCESS_DENIED';
        $taskAssigned = $task !== null && ($task->assigned_user_id === null
            || (string) $task->assigned_user_id === (string) $actor->getKey());
        if (!$taskAssigned) $failures[] = 'TASK_ASSIGNED_TO_OTHER_USER';
        if ((string) $doc->requester_user_id === (string) $actor->getKey()) $failures[] = 'SELF_APPROVAL_DENIED';
        $ready = $read && $process && $expectedIdentity && $taskAssigned
            && (string) $doc->requester_user_id !== (string) $actor->getKey();
        return [
            'user_id' => (string) $actor->getKey(), 'role' => $role, 'level' => $level,
            'identity_active' => (bool) $identity['active'], 'role_level_matches_stage' => $expectedIdentity,
            'server_pt_scope' => ['source' => (string) ($scopeInfo['source'] ?? 'unknown'),
                'companies' => array_values((array) ($scopeInfo['company_codes'] ?? [])), 'permits_document' => $scoped],
            'matrix_spatie' => $matrix,
            'can_read_this_record' => $read, 'can_process_this_record' => $ready,
            'failures' => array_values(array_unique($failures)),
        ];
    }

    /** Exact level row overrides role-wide row; ambiguity denies both rights. */
    private function matrixEvidence(User $actor, string $menuCode, string $viewName, string $processName): array
    {
        $out = ['matrix_view' => false, 'matrix_process' => false,
            'spatie_view' => (bool) $actor->can($viewName),
            'spatie_process' => (bool) $actor->can($processName),
            'effective_view' => false, 'effective_process' => false,
            'catalog_match' => false];
        $assignments = DB::table('user_access_assignments as a')
            ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
            ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
            ->where('a.user_id', $actor->getKey())->limit(2)
            ->get(['a.access_role_id', 'a.access_level_id', 'r.is_active as role_active',
                'l.is_active as level_active']);
        if ($assignments->count() !== 1) return $out;
        $assignment = $assignments->first();
        if (!(bool) $assignment->role_active || ($assignment->access_level_id !== null && !(bool) $assignment->level_active)) return $out;
        $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
            ->where('is_active', true)->first(['id']);
        if (!$portal) return $out;
        $menu = DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', $menuCode)->where('is_active', true)
            ->first(['id', 'permission_view', 'permission_update']);
        if (!$menu || (string) $menu->permission_view !== $viewName
            || (string) $menu->permission_update !== $processName) return $out;
        $out['catalog_match'] = true;
        $portalRows = DB::table('access_role_portal_permissions')
            ->where('access_role_id', $assignment->access_role_id)->where('portal_id', $portal->id)
            ->where(fn ($query) => $query->whereNull('access_level_id')
                ->orWhere('access_level_id', $assignment->access_level_id))
            ->get(['access_level_id', 'can_view']);
        $portalRow = $this->effectiveRow($portalRows->all(), $assignment->access_level_id);
        if (!$portalRow || !(bool) $portalRow->can_view) return $out;
        $menuRows = DB::table('access_role_menu_permissions')
            ->where('access_role_id', $assignment->access_role_id)->where('menu_id', $menu->id)
            ->where(fn ($query) => $query->whereNull('access_level_id')
                ->orWhere('access_level_id', $assignment->access_level_id))
            ->get(['access_level_id', 'can_view', 'can_edit']);
        $row = $this->effectiveRow($menuRows->all(), $assignment->access_level_id);
        if (!$row) return $out;
        $out['matrix_view'] = (bool) $row->can_view;
        $out['matrix_process'] = $out['matrix_view'] && (bool) $row->can_edit;
        $out['effective_view'] = $out['matrix_view'] && $out['spatie_view'];
        $out['effective_process'] = $out['matrix_process'] && $out['spatie_process'];
        return $out;
    }

    private function effectiveRow(array $rows, ?string $levelId): ?object
    {
        $exact = array_values(array_filter($rows, static fn ($row): bool => $levelId !== null
            && (string) $row->access_level_id === $levelId));
        if (count($exact) > 1) return null;
        if (count($exact) === 1) return $exact[0];
        $base = array_values(array_filter($rows, static fn ($row): bool => $row->access_level_id === null));
        return count($base) === 1 ? $base[0] : null;
    }

    private function routes(): array
    {
        $required = [
            ['POST', 'purchasing-v2/i06/executive/requests/{requestId}/decision'],
            ['GET', 'purchasing-v2/i15/ga/queue'],
            ['POST', 'purchasing-v2/i15/ga/requests/{requestId}/decide'],
            ['GET', 'purchasing-v2/i07/finance/queue'],
            ['POST', 'purchasing-v2/i07/finance/requests/{requestId}/decision'],
            ['GET', 'purchasing-v2/i08/finance/approver/queue'],
            ['POST', 'purchasing-v2/i08/finance/approver/requests/{requestId}/decision'],
            ['GET', 'purchasing-v2/i16/reimburse/queue'],
            ['POST', 'purchasing-v2/i16/reimburse/requests/{id}/decision/{role}'],
        ];
        $issues = [];
        foreach ($required as [$method, $suffix]) {
            $matches = [];
            foreach (Route::getRoutes()->getRoutes() as $route) {
                if (in_array($method, $route->methods(), true)
                    && str_ends_with(trim($route->uri(), '/'), $suffix)) $matches[] = $route;
            }
            if (count($matches) !== 1) {
                $issues[] = $method.' '.$suffix.' expected exactly once, got '.count($matches);
            } elseif (!in_array('auth:sanctum', $matches[0]->gatherMiddleware(), true)) {
                $issues[] = $method.' '.$suffix.' missing auth:sanctum';
            }
        }
        return ['checked' => count($required), 'issues' => $issues];
    }

    private function isUlid(string $value): bool
    {
        return preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $value) === 1;
    }
}
