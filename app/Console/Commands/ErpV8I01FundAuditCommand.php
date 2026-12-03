<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as LevelPolicy;
use App\Domain\PurchasingV2\FundRequestV2V7I04ExecutiveTaskContract as TaskContract;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2ExecutiveService;
use App\Services\PurchasingV2\FundRequestV2MatrixAccessService;
use App\Services\PurchasingV2\FundRequestV2V7I01MatrixIdentityResolver;
use App\Services\PurchasingV2\FundRequestV2V7I03DataScopeService;
use App\Services\PurchasingV2\FundRequestV2V7I05ChamberApprovalGate;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as LegacyCatalog;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * ERP-V8 I01. For an authenticated SERVER OPERATOR using Artisan ONLY.
 * SELECT-only diagnostics, not an approval, grant, repair, or API endpoint.
 * Includes both modes and explains the intersection of V7 policy, matrix,
 * Spatie, HR-derived PT scope, and strict pending-task contract.
 */
final class ErpV8I01FundAuditCommand extends Command
{
    protected $signature = 'erp-v8:dana-audit-i01
        {--user= : Exact users.id (ULID) of the Executive to inspect}
        {--request= : Exact pur_v2_requests.id (ULID) to inspect}
        {--company= : BKJB, MDMF, or APB}
        {--chamber= : Exact persisted source_chamber code}
        {--mode=ALL : PENGAJUAN, REIMBURSE, or ALL}
        {--sample=40 : Number of submitted documents to diagnose, 0..200}
        {--count-tasks : Extra aggregate counts by PT/chamber/mode, potentially costly on large DB}
        {--live-queue : Run the existing bounded Executive queue reader for comparison}
        {--format=text : text or json}';

    protected $description = 'ERP V8 I01 read-only diagnosis: Executive chamber identity, Matrix/Spatie, PT, task and Fund/Reimburse queue';

    public function handle(
        FundRequestV2V7I01MatrixIdentityResolver $identities,
        FundRequestV2V7I03DataScopeService $scopes,
        FundRequestV2V7I05ChamberApprovalGate $gate,
        FundRequestV2MatrixAccessService $access,
        FundRequestV2ExecutiveService $executive,
    ): int {
        $company = strtoupper(trim((string) $this->option('company')));
        $chamber = strtoupper(trim((string) $this->option('chamber')));
        $mode = strtoupper(trim((string) $this->option('mode')));
        $format = strtolower(trim((string) $this->option('format')));
        $count = filter_var($this->option('sample'), FILTER_VALIDATE_INT);
        if (($company !== '' && !in_array($company, ['BKJB', 'MDMF', 'APB'], true))
            || ($chamber !== '' && !isset(LegacyCatalog::CHAMBERS[$chamber]))
            || !in_array($mode, ['PENGAJUAN', 'REIMBURSE', 'ALL'], true)
            || !in_array($format, ['text', 'json'], true)
            || $count === false || $count < 0 || $count > 200) {
            $this->error('Parameter tidak valid. Gunakan --help; sample 0..200.');
            return self::FAILURE;
        }
        $required = ['users', 'user_access_assignments', 'access_roles', 'access_levels',
            'access_portals', 'access_menus', 'access_role_portal_permissions',
            'access_role_menu_permissions', 'pur_v2_requests', 'pur_v2_approval_tasks'];
        $missing = array_values(array_filter($required, static fn (string $table): bool => !Schema::hasTable($table)));
        $report = [
            'patch' => 'ERP-V8-I01',
            'generated_at' => now()->toIso8601String(),
            'readonly' => true,
            'filters' => ['company' => $company ?: null, 'chamber' => $chamber ?: null,
                'mode' => $mode, 'sample' => $count],
            'missing_tables' => $missing,
            'feature_flags' => [
                'executive_decisions_enabled' => config('purchasing_v2_i06.executive_decisions_enabled') === true,
                'reimburse_enabled' => config('purchasing_v2_i16.enabled') === true,
            ],
            'findings' => [],
            'summary' => [],
            'live_queue' => null,
            'actor' => null,
            'documents' => [],
        ];
        if ($missing !== []) {
            $report['findings'][] = 'SCHEMA_MISSING';
            $this->renderReport($report, $format);
            return self::FAILURE;
        }
        $userId = trim((string) $this->option('user'));
        $requestId = trim((string) $this->option('request'));
        $actor = null;
        if ($userId !== '') {
            $actor = User::query()->whereKey($userId)->first();
            if (!$actor) {
                $report['findings'][] = 'USER_NOT_FOUND';
                $this->renderReport($report, $format);
                return self::FAILURE;
            }
            $report['actor'] = $this->actorReport($actor, $identities, $scopes, $gate);
            foreach ($report['actor']['findings'] as $finding) $report['findings'][] = $finding;
        }
        $base = DB::table('pur_v2_requests')->where('status', 'SUBMITTED');
        if ($company !== '') $base->where('company_code', $company);
        if ($chamber !== '') $base->where('source_chamber', $chamber);
        if ($mode !== 'ALL') $base->where('mode', $mode);
        $report['summary'] = (clone $base)
            ->select('mode', 'company_code', 'source_chamber')
            ->selectRaw('COUNT(*) as submitted')
            ->groupBy('mode', 'company_code', 'source_chamber')
            ->orderBy('company_code')->orderBy('source_chamber')->orderBy('mode')
            ->get()->map(static fn ($r): array => [
                'mode' => (string) $r->mode, 'company_code' => (string) $r->company_code,
                'source_chamber' => (string) $r->source_chamber, 'submitted' => (int) $r->submitted,
            ])->all();
        if ((bool) $this->option('count-tasks')) {
            foreach ($report['summary'] as &$group) {
                $groupQuery = DB::table('pur_v2_requests as r')
                    ->where('r.status', 'SUBMITTED')->where('r.mode', $group['mode'])
                    ->where('r.company_code', $group['company_code'])
                    ->where('r.source_chamber', $group['source_chamber']);
                $step = $group['mode'] === 'REIMBURSE' ? 'REIMBURSE_EXECUTIVE' : 'EXECUTIVE';
                $pending = static fn ($q) => $q->selectRaw('1')
                    ->from('pur_v2_approval_tasks as t')->whereColumn('t.request_id', 'r.id')
                    ->where('t.status', 'PENDING')->where('t.step_code', $step);
                $group['without_pending_task'] = (clone $groupQuery)->whereNotExists($pending)->count();
                $group['with_pending_task'] = $group['submitted'] - $group['without_pending_task'];
                $group['duplicate_pending_task'] = (clone $groupQuery)
                    ->whereRaw('(SELECT COUNT(*) FROM pur_v2_approval_tasks AS t WHERE t.request_id = r.id AND t.status = ? AND t.step_code = ?) > 1',
                        ['PENDING', $step])->count();
            }
            unset($group);
        }
        if ($actor !== null && (bool) $this->option('live-queue')) {
            $report['live_queue'] = [];
            foreach ($mode === 'ALL' ? ['PENGAJUAN', 'REIMBURSE'] : [$mode] as $modeKey) {
                try {
                    $queue = $executive->queue($actor, $company ?: null, $chamber ?: null, $modeKey);
                    $report['live_queue'][$modeKey] = [
                        'items_returned' => count((array) ($queue['items'] ?? [])),
                        'has_more' => (bool) ($queue['has_more'] ?? false),
                        'scan_truncated' => (bool) ($queue['scan_truncated'] ?? false),
                    ];
                } catch (Throwable $e) {
                    $report['live_queue'][$modeKey] = ['error_code' => class_basename($e)];
                    $report['findings'][] = 'LIVE_QUEUE_ERROR:' . class_basename($e);
                }
            }
        }
        if ($requestId !== '') {
            $document = FundRequestV2::query()->whereKey($requestId)->first();
            if ($document === null) {
                $report['findings'][] = 'REQUEST_NOT_FOUND';
                $this->renderReport($report, $format);
                return self::FAILURE;
            }
            $report['documents'][] = $this->documentReport($document, $actor, $access, $gate, $scopes,
                $report['actor']['per_chamber'] ?? []);
        } elseif ($count > 0) {
            // Explicitly bounded document sample; aggregate above remains independent.
            foreach ((clone $base)->orderByDesc('submitted_at')->orderByDesc('id')->limit($count)
                ->get(['id']) as $row) {
                $document = FundRequestV2::query()->whereKey($row->id)->first();
                if ($document === null) continue; // concurrent delete/transition during read
                $report['documents'][] = $this->documentReport($document, $actor, $access, $gate, $scopes,
                    $report['actor']['per_chamber'] ?? []);
            }
        }
        $reasons = [];
        foreach ($report['documents'] as $document) {
            foreach ($document['reasons'] as $reason) $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
        }
        arsort($reasons);
        $report['reason_counts_in_sample'] = $reasons;
        $report['findings'] = array_values(array_unique($report['findings']));
        $this->renderReport($report, $format);
        return self::SUCCESS;
    }

    private function actorReport(User $actor, FundRequestV2V7I01MatrixIdentityResolver $identities,
        FundRequestV2V7I03DataScopeService $scopes, FundRequestV2V7I05ChamberApprovalGate $gate): array
    {
        $id = (string) $actor->getKey();
        $assignments = DB::table('user_access_assignments as a')
            ->leftJoin('access_roles as r', 'r.id', '=', 'a.access_role_id')
            ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
            ->where('a.user_id', $id)->get(['a.access_role_id', 'a.access_level_id',
                'r.code as role', 'r.is_active as role_active', 'l.code as level', 'l.is_active as level_active']);
        $identity = $identities->resolve($actor); // exact production V7 resolver
        $findings = [];
        if (!(bool) $actor->is_active) $findings[] = 'USER_INACTIVE';
        if ($assignments->count() === 0) $findings[] = 'ASSIGNMENT_MISSING';
        if ($assignments->count() > 1) $findings[] = 'ASSIGNMENT_DUPLICATED';
        if ($assignments->count() === 1 && !$identity['active']) $findings[] = 'ASSIGNMENT_OR_LEVEL_INACTIVE_OR_NULL';
        try {
            $scope = $scopes->scopeForActor($actor); // same assigned HR/PT resolver as runtime
            $companies = array_values(array_unique(array_map('strval', (array) ($scope['company_codes'] ?? []))));
            $outletCounts = [];
            foreach ((array) ($scope['outlet_ids_by_company'] ?? []) as $code => $ids) {
                $outletCounts[(string) $code] = count((array) $ids);
            }
            if ($companies === []) $findings[] = 'PT_SCOPE_EMPTY';
        } catch (Throwable $e) {
            $scope = [];
            $companies = [];
            $outletCounts = [];
            $findings[] = 'PT_SCOPE_RESOLVER_ERROR:' . class_basename($e);
        }
        $perChamber = [];
        foreach (array_keys(LegacyCatalog::CHAMBERS) as $chamber) {
            $perChamber[$chamber] = $this->matrixEvidence($actor, $identity, $chamber);
        }
        try {
            $viewPairs = $gate->candidatePairs($actor, false)->map(
                static fn ($p): string => (string) $p->company_code . '/' . (string) $p->chamber_code
            )->values()->all();
            $processPairs = $gate->candidatePairs($actor, true)->map(
                static fn ($p): string => (string) $p->company_code . '/' . (string) $p->chamber_code
            )->values()->all();
        } catch (Throwable $e) {
            $viewPairs = [];
            $processPairs = [];
            $findings[] = 'CANDIDATE_PAIRS_ERROR:' . class_basename($e);
        }
        if ($viewPairs === []) $findings[] = 'EXECUTIVE_QUEUE_HAS_NO_VIEW_PAIRS';
        if ($processPairs === []) $findings[] = 'EXECUTIVE_QUEUE_HAS_NO_PROCESS_PAIRS';
        return [
            'user_id' => $id,
            'active' => (bool) $actor->is_active,
            'assignment_count' => $assignments->count(),
            'assignment_rows' => $assignments->map(static fn ($r): array => [
                'role' => (string) ($r->role ?? ''), 'level' => (string) ($r->level ?? ''),
                'role_active' => (bool) ($r->role_active ?? false),
                'level_active' => (bool) ($r->level_active ?? false),
                'level_is_null' => $r->access_level_id === null,
            ])->all(),
            'runtime_identity' => ['role' => $identity['role'], 'level' => $identity['level'],
                'active' => (bool) $identity['active']],
            'scope' => ['company_codes' => $companies, 'outlet_counts' => $outletCounts,
                'source' => (string) ($scope['source'] ?? 'unavailable'),
                'unresolved_count' => count((array) ($scope['unresolved'] ?? []))],
            'per_chamber' => $perChamber,
            'view_pairs' => $viewPairs, 'process_pairs' => $processPairs,
            'findings' => $findings,
        ];
    }

    /** Same exact-level-over-role grant precedence as V7 I05; duplicate rows deny. */
    private function matrixEvidence(User $actor, array $identity, string $chamber): array
    {
        $result = [
            'expected_level' => LevelPolicy::expectedExecutiveLevel($chamber),
            'role_level_matches' => false,
            'portal_active' => false, 'portal_grant' => null,
            'menu_code' => null, 'menu_active' => false, 'menu_contract_valid' => false,
            'menu_view' => null, 'menu_process' => null, 'grant_resolution' => [],
            'spatie_view' => false, 'spatie_process' => false,
        ];
        $entry = Catalog::chamberEntitlements()[$chamber] ?? null;
        if ($entry === null) return $result;
        $result['menu_code'] = $entry['approval_menu'];
        $role = strtoupper(trim((string) ($identity['role'] ?? '')));
        $level = strtoupper(trim((string) ($identity['level'] ?? '')));
        $result['role_level_matches'] = (bool) ($identity['active'] ?? false)
            && (($role === 'EXECUTIVE' && LevelPolicy::isExecutiveLevelForChamber($level, $chamber))
                || ($role === 'ADMIN' && $level === 'DEFAULT'));
        $result['spatie_view'] = (bool) $actor->can($entry['approval_view']);
        $result['spatie_process'] = (bool) $actor->can($entry['approval_process']);
        $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
            ->where('is_active', true)->first(['id']);
        $result['portal_active'] = $portal !== null;
        if ($portal === null || empty($identity['role_id']) || empty($identity['level_id'])) return $result;
        $portalGrant = $this->effectiveGrant('access_role_portal_permissions', 'portal_id',
            (string) $portal->id, $identity, ['can_view']);
        $result['grant_resolution']['portal'] = $portalGrant['resolution'];
        $result['portal_grant'] = $portalGrant['row']?->can_view === null
            ? null : (bool) $portalGrant['row']->can_view;
        $menu = DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', $entry['approval_menu'])->where('is_active', true)
            ->first(['id', 'permission_view', 'permission_update']);
        $result['menu_active'] = $menu !== null;
        if ($menu === null) return $result;
        $result['menu_contract_valid'] = (string) $menu->permission_view === $entry['approval_view']
            && (string) $menu->permission_update === $entry['approval_process'];
        if (!$result['menu_contract_valid']) return $result;
        $menuGrant = $this->effectiveGrant('access_role_menu_permissions', 'menu_id',
            (string) $menu->id, $identity, ['can_view', 'can_edit']);
        $result['grant_resolution']['menu'] = $menuGrant['resolution'];
        $result['menu_view'] = $menuGrant['row']?->can_view === null
            ? null : (bool) $menuGrant['row']->can_view;
        $result['menu_process'] = $menuGrant['row']?->can_edit === null
            ? null : (bool) $menuGrant['row']->can_edit && $result['menu_view'] === true;
        return $result;
    }

    private function effectiveGrant(string $table, string $resourceColumn, string $resourceId,
        array $identity, array $fields): array
    {
        $rows = DB::table($table)->where('access_role_id', $identity['role_id'])
            ->where($resourceColumn, $resourceId)
            ->where(static fn ($q) => $q->whereNull('access_level_id')
                ->orWhere('access_level_id', $identity['level_id']))
            ->get(array_merge(['access_level_id'], $fields));
        $specific = $rows->filter(static fn ($row): bool =>
            (string) ($row->access_level_id ?? '') === (string) $identity['level_id'])->values();
        $general = $rows->filter(static fn ($row): bool => $row->access_level_id === null)->values();
        if ($specific->count() > 1) return ['row' => null, 'resolution' => 'DUPLICATE_SPECIFIC_DENY'];
        if ($specific->count() === 1) return ['row' => $specific->first(), 'resolution' => 'EXACT_LEVEL'];
        if ($general->count() !== 1) return ['row' => null,
            'resolution' => $general->count() > 1 ? 'DUPLICATE_ROLE_DENY' : 'MISSING'];
        return ['row' => $general->first(), 'resolution' => 'ROLE_FALLBACK'];
    }

    private function documentReport(FundRequestV2 $document, ?User $actor, FundRequestV2MatrixAccessService $access,
        FundRequestV2V7I05ChamberApprovalGate $gate, FundRequestV2V7I03DataScopeService $scopes,
        array $matrix): array
    {
        $mode = (string) $document->mode;
        $chamber = (string) $document->source_chamber;
        $tasks = $document->approvalTasks()->where('status', 'PENDING')
            ->where('step_code', $mode === 'REIMBURSE' ? 'REIMBURSE_EXECUTIVE' : 'EXECUTIVE')->limit(3)->get();
        $reasons = [];
        if ($document->status !== 'SUBMITTED') $reasons[] = 'STATUS_NOT_SUBMITTED';
        if (LevelPolicy::expectedExecutiveLevel($chamber) === null) $reasons[] = 'CHAMBER_NOT_MAPPED_V7';
        if ((string) $document->approval_chamber !== $chamber) $reasons[] = 'APPROVAL_CHAMBER_MISMATCH';
        if (!in_array((string) $document->company_code, ['BKJB', 'MDMF', 'APB'], true)) $reasons[] = 'INVALID_COMPANY';
        if ($chamber === 'WAREHOUSE' && (string) $document->company_code !== 'APB') $reasons[] = 'WAREHOUSE_COMPANY_MISMATCH';
        if ($document->scope_type === 'OUTLET' && ($chamber !== 'OPERASIONAL' || !$document->outlet_id))
            $reasons[] = 'INVALID_OUTLET_SCOPE';
        if ($tasks->count() === 0) $reasons[] = 'PENDING_EXECUTIVE_TASK_MISSING';
        if ($tasks->count() > 1) $reasons[] = 'PENDING_EXECUTIVE_TASK_DUPLICATED';
        $task = TaskContract::pendingTask($document, $tasks);
        if ($tasks->count() === 1 && $task === null) $reasons[] = 'TASK_CONTRACT_MISMATCH';
        if ($mode === 'REIMBURSE' && config('purchasing_v2_i16.enabled') !== true) $reasons[] = 'REIMBURSE_FEATURE_DISABLED';
        if (config('purchasing_v2_i06.executive_decisions_enabled') !== true) $reasons[] = 'EXECUTIVE_DECISIONS_DISABLED';
        $capabilities = null;
        $engineView = null;
        $engineProcess = null;
        if ($actor !== null) {
            $actorId = (string) $actor->getKey();
            if ((string) $document->requester_user_id === $actorId) $reasons[] = 'SELF_APPROVAL_DENIED';
            if ($task !== null && $task->assigned_user_id !== null
                && (string) $task->assigned_user_id !== $actorId) $reasons[] = 'TASK_ASSIGNED_TO_OTHER_USER';
            $e = $matrix[$chamber] ?? null;
            if ($e === null || !$e['role_level_matches']) $reasons[] = 'EXECUTIVE_ROLE_LEVEL_MISMATCH';
            if ($e !== null) {
                if (!$e['portal_active'] || $e['portal_grant'] !== true) $reasons[] = 'MATRIX_PORTAL_VIEW_DENIED';
                if (!$e['menu_active'] || !$e['menu_contract_valid']) $reasons[] = 'MATRIX_APPROVAL_MENU_MISSING_OR_INVALID';
                if ($e['menu_view'] !== true) $reasons[] = 'MATRIX_MENU_VIEW_DENIED';
                if ($e['menu_process'] !== true) $reasons[] = 'MATRIX_MENU_PROCESS_DENIED';
                if (!$e['spatie_view']) $reasons[] = 'SPATIE_APPROVAL_VIEW_DENIED';
                if (!$e['spatie_process']) $reasons[] = 'SPATIE_APPROVAL_PROCESS_DENIED';
            }
            try {
                if (!$scopes->permits($actor, $document)) $reasons[] = 'PT_OR_OUTLET_SCOPE_DENIED';
            } catch (Throwable $e) {
                $reasons[] = 'PT_SCOPE_CHECK_ERROR:' . class_basename($e);
            }
            try {
                $capabilities = $gate->capabilities($actor, $document);
                if (!$capabilities['can_view']) $reasons[] = 'V7_GATE_VIEW_DENIED';
                if (!$capabilities['can_process']) $reasons[] = 'V7_GATE_PROCESS_DENIED';
            } catch (Throwable $e) {
                $reasons[] = 'V7_GATE_ERROR:' . class_basename($e);
            }
            try {
                $access->assertCanViewExecutiveDocument($document, $actor);
                $engineView = true;
            } catch (Throwable $e) {
                $engineView = false;
                $reasons[] = 'ENGINE_VIEW_DENIED:' . class_basename($e);
            }
            try {
                $access->assertCanView($document, $actor);
                $access->authorize($document, 'EXECUTIVE_APPROVE', $actorId);
                $engineProcess = true;
            } catch (Throwable $e) {
                $engineProcess = false;
                $reasons[] = 'ENGINE_PROCESS_DENIED:' . class_basename($e);
            }
        }
        return [
            'request_id' => (string) $document->getKey(),
            'mode' => $mode, 'status' => (string) $document->status,
            'company_code' => (string) $document->company_code,
            'source_chamber' => $chamber, 'approval_chamber' => (string) $document->approval_chamber,
            'scope_type' => (string) $document->scope_type, 'outlet_id' => $document->outlet_id,
            'is_actor_requester' => $actor !== null && (string) $document->requester_user_id === (string) $actor->getKey(),
            'pending_task_count_bounded' => $tasks->count(), 'task_contract_valid' => $task !== null,
            'task_assigned_to_actor' => $task !== null && ($task->assigned_user_id === null
                || ($actor !== null && (string) $task->assigned_user_id === (string) $actor->getKey())),
            'gate' => $capabilities, 'engine_can_view' => $engineView,
            'engine_can_process_eligibility' => $engineProcess,
            // This is a diagnostic eligibility hint, NOT the ability to execute a POST.
            'task_actionable_if_all_checks_pass' => $task !== null && ($capabilities['can_process'] ?? false)
                && $engineProcess === true && !in_array('TASK_ASSIGNED_TO_OTHER_USER', $reasons, true)
                && !in_array('REIMBURSE_FEATURE_DISABLED', $reasons, true)
                && !in_array('EXECUTIVE_DECISIONS_DISABLED', $reasons, true),
            'reasons' => array_values(array_unique($reasons)),
        ];
    }

    private function renderReport(array $report, string $format): void
    {
        if ($format === 'json') {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return;
        }
        $this->info('ERP V8 I01 — DIAGNOSTIC ONLY / NO DB MUTATION');
        $this->line('Flags: executive=' . ($report['feature_flags']['executive_decisions_enabled'] ? 'ON' : 'OFF')
            . ', reimburse=' . ($report['feature_flags']['reimburse_enabled'] ? 'ON' : 'OFF'));
        if ($report['missing_tables'] !== []) $this->warn('Missing tables: ' . implode(', ', $report['missing_tables']));
        foreach ($report['findings'] as $f) $this->warn('FINDING: ' . $f);
        if ($report['actor'] !== null) {
            $a = $report['actor'];
            $this->line('Actor: ' . $a['user_id'] . ' | '
                . ($a['runtime_identity']['role'] ?: '-') . '/' . ($a['runtime_identity']['level'] ?: '-')
                . ' | identity valid=' . ($a['runtime_identity']['active'] ? 'YES' : 'NO'));
            $this->line('PT: ' . implode(', ', $a['scope']['company_codes']) . ' | from=' . $a['scope']['source']);
            $this->line('Queue view pairs: ' . (implode(', ', $a['view_pairs']) ?: '(none)'));
            $this->line('Queue process pairs: ' . (implode(', ', $a['process_pairs']) ?: '(none)'));
            foreach ($a['per_chamber'] as $c => $e) {
                $this->line(sprintf('  %s: role=%s portal=%s menu=%s view=%s process=%s spatie=%s/%s',
                    $c, $e['role_level_matches'] ? 'Y' : 'N', $e['portal_grant'] === true ? 'Y' : 'N',
                    $e['menu_contract_valid'] ? 'Y' : 'N', $e['menu_view'] === true ? 'Y' : 'N',
                    $e['menu_process'] === true ? 'Y' : 'N', $e['spatie_view'] ? 'Y' : 'N',
                    $e['spatie_process'] ? 'Y' : 'N'));
            }
        }
        if ($report['summary'] !== []) {
            foreach ($report['summary'] as $group) {
                $this->line(sprintf('SUBMITTED %s %s/%s: %d%s', $group['mode'], $group['company_code'],
                    $group['source_chamber'], $group['submitted'],
                    isset($group['without_pending_task']) ? ' | missing=' . $group['without_pending_task']
                        . ' duplicate=' . $group['duplicate_pending_task'] : ''));
            }
        }
        else $this->line('Tidak ada SUBMITTED untuk filter yang diberikan.');
        if ($report['live_queue'] !== null) {
            $this->line('Existing queue reader: ' . json_encode($report['live_queue'], JSON_UNESCAPED_SLASHES));
        }
        foreach ($report['documents'] as $document) {
            $this->line($document['request_id'] . ' [' . $document['mode'] . '] '
                . $document['company_code'] . '/' . $document['source_chamber'] . ': '
                . ($document['reasons'] === [] ? 'NO FLAG IN READ-ONLY CHECK' : implode(', ', $document['reasons'])));
        }
        $this->comment('Details: re-run with --format=json; use --request=ULID for exact task analysis.');
        $this->comment('No grant, task, status, payment, GL, approval, or database row was created/changed.');
    }
}
