<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserManagementService;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * ERP-AF-V1-I01. Audit-only command; NEVER provision/sync/grant/revoke permissions.
 * Queries are SELECT/metadata only. It deliberately does not call ->can(),
 * ->syncPermissions(), ensureReady(), nor write to the application database.
 * Document-level approval and HTTP bearer-token validity cannot be proved from CLI.
 */
final class ErpAfV1I01AuthFinanceAuditCommand extends Command
{
    protected $signature = 'erp-af:i01-audit
        {--nisj=10012501000 : Exact NISJ of user to inspect}
        {--out= : New JSON basename saved under private storage; never overwrites}';

    protected $description = 'ERP-AF V1 I01 read-only audit: actor Matrix/Spatie/Sanctum, finance schema, fund approval prerequisites and route inventory';

    public function handle(UserManagementService $accessService): int
    {
        $nisj = trim((string) $this->option('nisj'));
        if ($nisj === '' || strlen($nisj) > 64) {
            $this->error('Specify one exact --nisj (max 64 characters).');
            return self::FAILURE;
        }
        $report = [
            'version' => 'ERP-AF-V1-I01',
            'generated_at' => now()->toIso8601String(),
            'read_only' => true,
            'source_of_truth' => 'Authorization only: active assignment + effective exact-level Matrix + Spatie guard. Final approval additionally requires document gate.',
            'checks' => [],
            'actor' => ['status' => 'UNKNOWN'],
            'auth' => ['status' => 'UNKNOWN'],
            'fund_request' => ['status' => 'UNKNOWN', 'document_level_approval' => 'UNKNOWN'],
            'finance' => ['status' => 'UNKNOWN'],
            'routes' => [],
            'limits' => [
                'No HTTP request, bearer-token possession, browser performance, or document decision was executed.',
                'No permissions, personal access tokens, financial postings, or access assignments were changed.',
                'Live DB may differ from the uploaded schema-only dbPOS.zip.',
            ],
        ];
        try {
            $required = [
                'users', 'user_access_assignments', 'access_roles', 'access_levels',
                'access_portals', 'access_menus', 'access_role_portal_permissions',
                'access_role_menu_permissions', 'payment_methods',
                'finance_v11_company_coas', 'finance_v11_coa_mappings',
                'finance_outlet_company_mappings', 'personal_access_tokens',
            ];
            foreach ($required as $name) {
                $exists = Schema::hasTable($name);
                $this->record($report, 'table.'.$name, $exists ? 'PASS' : 'FAIL', $exists ? 'present' : 'missing');
            }
            $report['auth']['guard_configuration'] = [
                'default' => (string) config('auth.defaults.guard', ''),
                'sanctum_driver' => (string) config('auth.guards.sanctum.driver', ''),
                'spatie_teams' => (bool) config('permission.teams', false),
            ];
            $spatieTables = [];
            foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $key) {
                $spatieTables[$key] = $this->spatieTableName($key);
                $exists = Schema::hasTable($spatieTables[$key]);
                $this->record($report, 'table.spatie.'.$key, $exists ? 'PASS' : 'FAIL', $exists ? 'present' : 'missing');
            }
            if (Schema::hasTable('users')) {
                $matches = User::query()->where('nisj', $nisj)->limit(2)->get();
                if ($matches->count() !== 1) {
                    $report['actor'] = ['status' => 'FAIL', 'reason' => $matches->count() === 0 ? 'NISJ_NOT_FOUND' : 'NISJ_AMBIGUOUS'];
                    $this->record($report, 'actor.found', 'FAIL', $report['actor']['reason']);
                } else {
                    $this->auditActor($matches->first(), $accessService, $spatieTables, $report);
                }
            }
            $this->auditFinance($report);
            $this->auditRoutes($report);
            $report['status'] = in_array('FAIL', array_column($report['checks'], 'status'), true) ? 'FAIL' : 'UNKNOWN';
            // UNKNOWN is intentional: a CLI precondition audit is not an HTTP or document approval test.
            $report['checks_count'] = count($report['checks']);
            $this->writeReport($report);
            return self::SUCCESS; // diagnostic failure is data, not a runtime crash
        } catch (Throwable $e) {
            $this->error('I01 READ-ONLY AUDIT STOP: '.get_class($e).' - '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function auditActor(User $actor, UserManagementService $accessService, array $tables, array &$report): void
    {
        $uid = (string) $actor->getKey();
        $morph = (string) $actor->getMorphClass();
        $report['actor'] = [
            'status' => $actor->is_active ? 'PASS' : 'FAIL',
            'user_id_sha256' => hash('sha256', $uid),
            'active' => (bool) $actor->is_active,
            'morph_class' => $morph,
        ];
        $this->record($report, 'actor.active', $actor->is_active ? 'PASS' : 'FAIL', $actor->is_active ? 'active' : 'inactive');
        $required = ['user_access_assignments', 'access_roles', 'access_levels', 'access_portals',
            'access_menus', 'access_role_portal_permissions', 'access_role_menu_permissions'];
        if (!$this->hasAllTables($required)) {
            $this->record($report, 'actor.matrix', 'UNKNOWN', 'Required Access Matrix tables missing');
            return;
        }
        $assignmentRows = DB::table('user_access_assignments as a')
            ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
            ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
            ->where('a.user_id', $uid)
            ->limit(2)->get(['a.access_role_id', 'a.access_level_id', 'r.code as role_code',
                'r.is_active as role_active', 'l.code as level_code', 'l.is_active as level_active']);
        if ($assignmentRows->count() !== 1) {
            $report['auth']['status'] = 'FAIL';
            $this->record($report, 'actor.assignment', 'FAIL', 'Expected exactly one access assignment; found '.$assignmentRows->count());
            return;
        }
        $assignment = $assignmentRows->first();
        $roleId = (string) $assignment->access_role_id;
        $levelId = $assignment->access_level_id === null ? null : (string) $assignment->access_level_id;
        $role = strtoupper(trim((string) $assignment->role_code));
        $level = strtoupper(trim((string) ($assignment->level_code ?? '')));
        $report['actor']['access_role'] = $role;
        $report['actor']['access_level'] = $level;
        $report['actor']['assignment_active'] = (bool) $assignment->role_active && (bool) $assignment->level_active;
        $report['actor']['admin_default'] = $role === 'ADMIN' && $level === 'DEFAULT';
        $this->record($report, 'actor.admin_default', $report['actor']['admin_default'] ? 'PASS' : 'FAIL',
            $role.'/'.$level);
        $this->record($report, 'actor.assignment_active', $report['actor']['assignment_active'] ? 'PASS' : 'FAIL',
            'role and level must be active');

        $spatieReady = $this->hasAllTables(array_values($tables));
        $granted = [];
        $roleNames = [];
        $direct = [];
        $inherited = [];
        if ($spatieReady) {
            $direct = DB::table($tables['model_has_permissions'].' as mp')
                ->join($tables['permissions'].' as p', 'p.id', '=', 'mp.permission_id')
                ->where('mp.model_id', $uid)->where('mp.model_type', $morph)
                ->orderBy('p.name')->get(['p.name', 'p.guard_name'])->map(fn ($row) => [
                    'name' => (string) $row->name, 'guard' => (string) $row->guard_name,
                ])->all();
            $roles = DB::table($tables['model_has_roles'].' as mr')
                ->join($tables['roles'].' as r', 'r.id', '=', 'mr.role_id')
                ->where('mr.model_id', $uid)->where('mr.model_type', $morph)
                ->get(['r.id', 'r.name', 'r.guard_name']);
            $roleNames = $roles->map(fn ($row) => ['name' => (string) $row->name,
                'guard' => (string) $row->guard_name])->all();
            $roleIds = $roles->pluck('id')->all();
            if ($roleIds !== []) {
                $inherited = DB::table($tables['role_has_permissions'].' as rp')
                    ->join($tables['permissions'].' as p', 'p.id', '=', 'rp.permission_id')
                    ->whereIn('rp.role_id', $roleIds)->orderBy('p.name')
                    ->get(['p.name', 'p.guard_name'])->map(fn ($row) => [
                        'name' => (string) $row->name, 'guard' => (string) $row->guard_name,
                    ])->all();
            }
            $guard = (string) config('auth.defaults.guard', 'web');
            foreach (array_merge($direct, $inherited) as $p) {
                if ($p['guard'] === $guard) $granted[$p['name']] = true;
            }
            $report['auth']['spatie'] = [
                'expected_guard' => $guard,
                'roles' => $roleNames,
                'direct_permissions' => $direct,
                'inherited_permissions' => $inherited,
                'effective_permission_count_expected_guard' => count($granted),
                'guard_mismatch_count' => count(array_filter(array_merge($direct, $inherited),
                    static fn (array $p): bool => $p['guard'] !== $guard)),
            ];
        } else {
            $this->record($report, 'actor.spatie', 'UNKNOWN', 'Spatie tables unavailable');
        }
        $snapshot = null;
        try {
            // THE THIRD PARAMETER IS MANDATORY. false/default could trigger ensureReady() writes.
            $snapshot = $accessService->buildSessionAccess($actor, null, true);
        } catch (Throwable $e) {
            $this->record($report, 'actor.session_snapshot', 'UNKNOWN', get_class($e).' (snapshot unavailable)');
        }
        if (is_array($snapshot)) {
            $report['auth']['snapshot'] = [
                'role' => $snapshot['role']['code'] ?? null,
                'level' => $snapshot['level']['code'] ?? null,
                'visible_portals' => array_values(array_map(static fn (array $p): string => (string) ($p['code'] ?? ''),
                    array_filter($snapshot['portals'] ?? [], static fn (array $p): bool => !empty($p['can_view'])))),
                'visible_menus_count' => count(array_filter($snapshot['menus'] ?? [],
                    static fn (array $m): bool => !empty($m['can_view']))),
            ];
        }
        $portalRows = DB::table('access_portals')->where('is_active', true)
            ->get(['id', 'code', 'name'])->all();
        $menuRows = DB::table('access_menus')->where('is_active', true)
            ->get(['id', 'portal_id', 'code', 'path', 'permission_view', 'permission_update'])->all();
        $rawPortal = DB::table('access_role_portal_permissions')->where('access_role_id', $roleId)
            ->where(static function ($q) use ($levelId): void {
                $q->whereNull('access_level_id');
                if ($levelId !== null) $q->orWhere('access_level_id', $levelId);
            })->get(['portal_id', 'access_level_id', 'can_view'])->all();
        $rawMenu = DB::table('access_role_menu_permissions')->where('access_role_id', $roleId)
            ->where(static function ($q) use ($levelId): void {
                $q->whereNull('access_level_id');
                if ($levelId !== null) $q->orWhere('access_level_id', $levelId);
            })->get(['menu_id', 'access_level_id', 'can_view', 'can_edit'])->all();
        $portalByCode = [];
        foreach ($portalRows as $p) $portalByCode[(string) $p->code] = $p;
        $menuByCode = [];
        foreach ($menuRows as $m) $menuByCode[(string) $m->code] = $m;
        $summaryMenus = [];
        $targetCodes = ['hr-dashboard', 'hr-user-management', 'hr-users'];
        foreach (array_merge($targetCodes, array_map(static fn (array $e): string => $e['approval_menu'],
            array_values(FundRequestV2V7I02MatrixCatalog::chamberEntitlements()))) as $menuCode) {
            $menu = $menuByCode[$menuCode] ?? null;
            if ($menu === null) {
                $summaryMenus[$menuCode] = ['status' => 'MISSING_CATALOG'];
                continue;
            }
            $matrix = $this->effectiveGrant($rawMenu, 'menu_id', (string) $menu->id, $levelId,
                ['can_view', 'can_edit']);
            $permission = (string) ($menu->permission_view ?? '');
            $summaryMenus[$menuCode] = [
                'matrix' => $matrix,
                'permission_view' => $permission === '' ? null : $permission,
                'spatie_view_db' => $permission === '' ? null : (isset($granted[$permission]) ? 'GRANTED' : ($spatieReady ? 'NOT_GRANTED' : 'UNKNOWN')),
            ];
        }
        $summaryPortals = [];
        foreach (['human-resource', 'finance', 'operational', 'pur-v2-fund-requests'] as $code) {
            $p = $portalByCode[$code] ?? null;
            $summaryPortals[$code] = $p ? $this->effectiveGrant($rawPortal, 'portal_id',
                (string) $p->id, $levelId, ['can_view']) : ['state' => 'MISSING_CATALOG'];
        }
        $report['auth']['target_portals'] = $summaryPortals;
        $report['auth']['target_menus'] = $summaryMenus;
        $report['auth']['matrix_inventory'] = [
            'active_portals' => count($portalRows), 'active_menus' => count($menuRows),
            'raw_role_level_portal_grants' => count($rawPortal),
            'raw_role_level_menu_grants' => count($rawMenu),
        ];
        // Catalog-wide Matrix/Spatie drift inventory. These are CANDIDATES:
        // role-level Matrix snapshots, Spatie roles, explicit guard and wildcard
        // behavior can differ. Never automatically synchronize based on this list.
        $potentialDrifts = [];
        $rawViewGrants = 0;
        $rawEditGrants = 0;
        $ambiguousMatrixRows = 0;
        foreach ($menuRows as $item) {
            $matrix = $this->effectiveGrant($rawMenu, 'menu_id', (string) $item->id, $levelId,
                ['can_view', 'can_edit']);
            if ($matrix['state'] === 'AMBIGUOUS') $ambiguousMatrixRows++;
            if (!empty($matrix['can_view'])) $rawViewGrants++;
            if (!empty($matrix['can_edit'])) $rawEditGrants++;
            foreach (['view' => 'permission_view', 'edit' => 'permission_update'] as $action => $column) {
                $enabled = $action === 'view' ? !empty($matrix['can_view']) : !empty($matrix['can_edit']);
                $required = trim((string) ($item->{$column} ?? ''));
                if (!$spatieReady || !$enabled || $required === '' || isset($granted[$required])) continue;
                if (count($potentialDrifts) < 150) {
                    $potentialDrifts[] = [
                        'menu' => (string) $item->code,
                        'action' => $action,
                        'required_permission' => $required,
                        'reason' => 'Granted by raw Matrix but absent as exact Spatie permission for configured guard',
                    ];
                }
            }
        }
        $report['auth']['catalog_wide'] = [
            'active_menu_count' => count($menuRows),
            'raw_matrix_view_grants' => $rawViewGrants,
            'raw_matrix_edit_grants' => $rawEditGrants,
            'ambiguous_exact_or_base_menu_grants' => $ambiguousMatrixRows,
            'spatie_exact_permission_drift_samples' => $potentialDrifts,
            'sample_cap' => 150,
            'warning' => 'Drift samples are investigative, not proof of missing effective HTTP ability (wildcards/special bridges may apply).',
        ];
        $this->record($report, 'auth.matrix.ambiguous_grants', $ambiguousMatrixRows > 0 ? 'FAIL' : 'PASS',
            (string) $ambiguousMatrixRows.' ambiguous active menu grants');
        $snapshotMenus = [];
        foreach (($snapshot['menus'] ?? []) as $m) $snapshotMenus[(string) ($m['code'] ?? '')] = $m;
        $snapshotPortals = [];
        foreach (($snapshot['portals'] ?? []) as $p) $snapshotPortals[(string) ($p['code'] ?? '')] = $p;
        $hrView = isset($snapshotPortals['human-resource']) && (bool) ($snapshotPortals['human-resource']['can_view'] ?? false);
        $umView = (bool) ($snapshotMenus['hr-user-management']['can_view'] ?? false);
        $umSpatie = isset($granted['user_management.view']);
        $report['auth']['hr'] = [
            'portal_snapshot_can_view' => isset($snapshotPortals['human-resource']) ? $hrView : 'UNKNOWN',
            'dashboard_snapshot_can_view' => isset($snapshotMenus['hr-dashboard']) ? (bool) $snapshotMenus['hr-dashboard']['can_view'] : 'UNKNOWN',
            'status' => $snapshot !== null ? ($hrView ? 'PASS' : 'FAIL') : 'UNKNOWN',
        ];
        $report['auth']['user_management'] = [
            'snapshot_can_view' => isset($snapshotMenus['hr-user-management']) ? $umView : 'UNKNOWN',
            'spatie_db_granted' => $spatieReady ? $umSpatie : 'UNKNOWN',
            'status' => $snapshot !== null && $spatieReady ? ($umView && $umSpatie ? 'PASS' : 'FAIL') : 'UNKNOWN',
        ];
        $this->record($report, 'auth.hr.prerequisite', $report['auth']['hr']['status'], 'Only Access Matrix/portal snapshot; API not tested');
        $this->record($report, 'auth.user_management.prerequisite', $report['auth']['user_management']['status'],
            'Snapshot view and persisted Spatie permission; API guard not tested');
        $this->auditTokens($uid, $morph, $report);
        $this->auditApproval($actor, $role, $level, $portalByCode, $menuByCode,
            $rawPortal, $rawMenu, $levelId, $granted, $spatieReady, $report);
        $report['auth']['status'] = 'UNKNOWN'; // actual authenticated API and UI remain unverified
    }

    private function auditTokens(string $uid, string $morph, array &$report): void
    {
        if (!Schema::hasTable('personal_access_tokens')) {
            $report['auth']['tokens'] = ['status' => 'UNKNOWN'];
            return;
        }
        $query = DB::table('personal_access_tokens')
            ->where('tokenable_id', $uid)->where('tokenable_type', $morph);
        $total = (clone $query)->count();
        $sample = (clone $query)->orderByDesc('id')->limit(25)
            ->get(['abilities', 'expires_at']); // never query the token or token hash
        $wildcards = 0;
        $expired = 0;
        $abilitiesSet = [];
        foreach ($sample as $token) {
            $decoded = json_decode((string) ($token->abilities ?? '[]'), true);
            if (!is_array($decoded)) $decoded = [];
            if (in_array('*', $decoded, true)) $wildcards++;
            foreach ($decoded as $ability) {
                if (is_string($ability) && strlen($ability) <= 100) $abilitiesSet[$ability] = true;
            }
            if ($token->expires_at !== null && strtotime((string) $token->expires_at) < time()) $expired++;
        }
        $report['auth']['tokens'] = [
            'status' => 'UNKNOWN', // only possession of an actual bearer can prove an HTTP request
            'count' => $total, 'sample_size' => $sample->count(),
            'sample_wildcard_abilities' => $wildcards,
            'sample_expired_by_expires_at' => $expired,
            'sample_ability_names' => array_keys($abilitiesSet),
            'remark' => 'Token contents excluded. Latest 25 only. A CLI audit cannot identify the token used by the browser.',
        ];
    }

    private function auditApproval(User $actor, string $role, string $level, array $portals, array $menus,
        array $portalRows, array $menuRows, ?string $levelId, array $granted, bool $spatieReady, array &$report): void
    {
        $rows = [];
        $portal = $portals[FundRequestV2V7I02MatrixCatalog::PORTAL_CODE] ?? null;
        $portalGrant = $portal ? $this->effectiveGrant($portalRows, 'portal_id',
            (string) $portal->id, $levelId, ['can_view']) : ['state' => 'MISSING_CATALOG'];
        $actorEligible = (bool) $actor->is_active && $role === 'ADMIN' && $level === 'DEFAULT';
        foreach (FundRequestV2V7I02MatrixCatalog::chamberEntitlements() as $chamber => $entitlement) {
            $menu = $menus[$entitlement['approval_menu']] ?? null;
            $grant = $menu ? $this->effectiveGrant($menuRows, 'menu_id',
                (string) $menu->id, $levelId, ['can_view', 'can_edit']) : ['state' => 'MISSING_CATALOG'];
            $viewName = $entitlement['approval_view'];
            $processName = $entitlement['approval_process'];
            $viewMatrix = $portalGrant['state'] === 'GRANTED' && !empty($grant['can_view']);
            $processMatrix = $viewMatrix && !empty($grant['can_edit']);
            $viewSpatie = isset($granted[$viewName]);
            $processSpatie = isset($granted[$processName]);
            $status = !$spatieReady ? 'UNKNOWN' : ($actorEligible && $viewMatrix && $processMatrix && $viewSpatie && $processSpatie
                ? 'PREREQUISITES_PASS' : 'BLOCKED');
            $rows[$chamber] = [
                'status' => $status,
                'admin_default_identity' => $actorEligible,
                'portal_matrix' => $portalGrant['state'],
                'menu_matrix' => $grant,
                'spatie_view_db' => $spatieReady ? $viewSpatie : 'UNKNOWN',
                'spatie_process_db' => $spatieReady ? $processSpatie : 'UNKNOWN',
                'document_level_approval' => 'UNKNOWN',
            ];
        }
        $report['fund_request'] = [
            'status' => 'UNKNOWN',
            'admin_default_identity' => $actorEligible,
            'chamber_permission_prerequisites' => $rows,
            'candidate_pairs_live' => 'NOT_EXECUTED',
            'document_level_approval' => 'UNKNOWN',
            'self_approval_configured' => (bool) config('erp_v11_i02.admin_self_approval_enabled', false),
            'note' => 'Mode, PT/outlet scope, requester, task stage, state, lock and idempotency MUST still pass the live server document gate. No approval was attempted.',
        ];
    }

    private function auditFinance(array &$report): void
    {
        $out = [];
        $paymentExists = Schema::hasTable('payment_methods');
        $out['payment_methods'] = [
            'table_present' => $paymentExists,
            'outlet_id_column_exists' => $paymentExists ? Schema::hasColumn('payment_methods', 'outlet_id') : 'UNKNOWN',
            'is_active_column_exists' => $paymentExists ? Schema::hasColumn('payment_methods', 'is_active') : 'UNKNOWN',
        ];
        $source = app_path('Http/Controllers/Api/V1/Finance/I09CompanyCoaMappingController.php');
        $sourceText = is_file($source) ? file_get_contents($source) : false;
        $out['controller'] = [
            'present' => $sourceText !== false,
            'sha256' => $sourceText !== false ? hash('sha256', $sourceText) : null,
            'reads_payment_methods_outlet_id' => $sourceText !== false
                ? (bool) preg_match('/payment_methods.{0,180}outlet_id/s', $sourceText) : 'UNKNOWN',
        ];
        $schemaMismatch = $paymentExists && !$out['payment_methods']['outlet_id_column_exists']
            && $out['controller']['reads_payment_methods_outlet_id'] === true;
        $this->record($report, 'finance.i09_payment_schema', $schemaMismatch ? 'FAIL' : ($sourceText === false ? 'UNKNOWN' : 'PASS'),
            $schemaMismatch ? 'I09 controller references payment_methods.outlet_id, but current table has no such column' : 'No proven direct mismatch');
        $out['company_coa_counts'] = [];
        if (Schema::hasTable('finance_v11_company_coas')) {
            foreach (['BKJB', 'MDMF', 'APB'] as $company) {
                $count = DB::table('finance_v11_company_coas')->where('company_code', $company)
                    ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_total, SUM(CASE WHEN is_postable = 1 AND is_header = 0 AND is_active = 1 THEN 1 ELSE 0 END) AS active_postable')->first();
                $out['company_coa_counts'][$company] = ['total' => (int) $count->total,
                    'active_total' => (int) $count->active_total,
                    'active_postable' => (int) $count->active_postable];
            }
        }
        $out['coa_mapping_counts'] = [];
        if (Schema::hasTable('finance_v11_coa_mappings')) {
            foreach (['BKJB', 'MDMF', 'APB'] as $company) {
                $out['coa_mapping_counts'][$company] = DB::table('finance_v11_coa_mappings')
                    ->where('company_code', $company)->count();
            }
        }
        $out['coa_import_source_sha256'] = is_file(database_path('data/erp_v11_i08_coa_source.json'))
            ? hash_file('sha256', database_path('data/erp_v11_i08_coa_source.json')) : null;
        $out['status'] = $schemaMismatch ? 'FAIL' : 'UNKNOWN';
        $out['note'] = 'Schema facts only; no migration, CoA import, GL posting, or account reassignment executed.';
        $report['finance'] = $out;
    }

    private function auditRoutes(array &$report): void
    {
        $groups = [
            'auth' => '/auth\/(login|me|logout)/i',
            'user_management' => '/user.management|user-management/i',
            'hr' => '/(^|\/)(hr|human-resource)(\/|$)/i',
            'fund_request' => '/purchasing.v2|fund.request|fund-request/i',
            'finance' => '/finance|coa.mapping|coa-mapping/i',
        ];
        $results = [];
        foreach ($groups as $group => $pattern) $results[$group] = ['count' => 0, 'samples' => []];
        foreach (app('router')->getRoutes() as $route) {
            $uri = (string) $route->uri();
            $name = (string) ($route->getName() ?? '');
            foreach ($groups as $group => $pattern) {
                if (!preg_match($pattern, $uri.' '.$name)) continue;
                $results[$group]['count']++;
                if (count($results[$group]['samples']) < 30) {
                    $results[$group]['samples'][] = [
                        'methods' => implode(',', $route->methods()), 'uri' => $uri,
                        'name' => $name, 'middleware' => array_values(array_map(
                            static fn ($middleware): string => is_string($middleware) ? $middleware : '[callable]',
                            $route->gatherMiddleware())),
                    ];
                }
            }
        }
        $report['routes'] = $results;
        $this->record($report, 'routes.user_management_registered', $results['user_management']['count'] > 0 ? 'PASS' : 'FAIL',
            'Examine route middleware against snapshot and Spatie. Samples capped at 30 per group.');
    }

    private function effectiveGrant(array $rows, string $key, string $id, ?string $levelId, array $fields): array
    {
        $base = [];
        $exact = [];
        foreach ($rows as $row) {
            if ((string) ($row->{$key} ?? '') !== $id) continue;
            if ($row->access_level_id === null) $base[] = $row;
            elseif ($levelId !== null && (string) $row->access_level_id === $levelId) $exact[] = $row;
        }
        $selected = count($exact) > 0 ? $exact : $base;
        if (count($selected) > 1) return ['state' => 'AMBIGUOUS', 'level' => count($exact) ? 'exact' : 'base'];
        if (count($selected) === 0) return ['state' => 'MISSING', 'level' => null];
        $result = ['state' => (bool) $selected[0]->{$fields[0]} ? 'GRANTED' : 'DENIED',
            'level' => count($exact) ? 'exact' : 'base'];
        foreach ($fields as $field) $result[$field] = (bool) $selected[0]->{$field};
        return $result;
    }

    private function hasAllTables(array $names): bool
    {
        foreach ($names as $name) if (!Schema::hasTable($name)) return false;
        return true;
    }

    private function spatieTableName(string $key): string
    {
        $value = (string) config('permission.table_names.'.$key, $key);
        if (!preg_match('/^[A-Za-z_][A-Za-z_0-9]*$/D', $value)) {
            throw new RuntimeException('Unsafe Spatie table config for '.$key);
        }
        return $value;
    }

    private function record(array &$report, string $code, string $status, string $reason): void
    {
        $report['checks'][] = ['id' => $code, 'status' => $status, 'detail' => $reason];
    }

    private function writeReport(array $report): void
    {
        $bytes = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        $filename = trim((string) $this->option('out'));
        if ($filename === '') {
            $this->line($bytes);
            return;
        }
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,90}\.json$/D', $filename)) {
            throw new RuntimeException('Use an alphanumeric JSON basename, without directory path.');
        }
        $directory = storage_path('app/private/erp-af-v1-i01');
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create private evidence directory.');
        }
        $path = $directory.DIRECTORY_SEPARATOR.$filename;
        $handle = @fopen($path, 'x'); // exclusive: never replace existing evidence
        if ($handle === false) throw new RuntimeException('Evidence already exists or cannot be created.');
        try {
            if (!flock($handle, LOCK_EX) || fwrite($handle, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Unable to write complete private evidence.');
            }
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        @chmod($path, 0600);
        $this->line('I01: '.($report['status'] ?? 'UNKNOWN').'; '.($report['checks_count'] ?? 0).' checks.');
        $this->line('Private JSON: '.$path);
        $this->warn('Do not post raw JSON publicly: permissions, route structure and account authorization are sensitive.');
    }
}

