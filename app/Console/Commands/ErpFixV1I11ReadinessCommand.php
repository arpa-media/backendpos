<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserManagementService;
use App\Support\ErpFixV1I10LegacyMatrixCatalog;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * I11-P01: READ ONLY authority inventory. Never edits role_has_permissions,
 * model_has_permissions, assignments, Matrix rows, tokens, or approvals.
 * A catalog-mapped permission is NOT evidence its Spatie role grant is valid.
 */
final class ErpFixV1I11ReadinessCommand extends Command
{
    protected $signature = 'erp-fix:i11-readiness
        {--user-id= : Optional ULID for read-only Matrix versus Spatie web parity}
        {--route-limit=80 : Number of static route entries to show (0..200)}
        {--strict : Exit nonzero while any authority or HTTP coverage blocker remains}';

    protected $description = 'Read-only I11 Matrix/Spatie/route inventory; no permission or DB writes';

    public function handle(): int
    {
        try {
            $limit = filter_var($this->option('route-limit'), FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 0 || $limit > 200) {
                throw new InvalidArgumentException('--route-limit must be 0..200.');
            }

            $config = [
                'auth_default_guard' => (string) config('auth.defaults.guard'),
                'web_guard_configured' => is_array(config('auth.guards.web')),
                'spatie_teams' => (bool) config('permission.teams', false),
            ];
            $guardReady = $config['auth_default_guard'] === 'web'
                && $config['web_guard_configured'] && ! $config['spatie_teams'];

            $permissionsTable = $this->spatieTable('permissions', 'permissions');
            $rolesTable = $this->spatieTable('roles', 'roles');
            $rolePivot = $this->spatieTable('role_has_permissions', 'role_has_permissions');
            $directPivot = $this->spatieTable('model_has_permissions', 'model_has_permissions');
            $userRolePivot = $this->spatieTable('model_has_roles', 'model_has_roles');
            foreach (['access_menus', 'access_portals', 'access_roles', 'access_levels',
                'user_access_assignments', $permissionsTable, $rolesTable, $rolePivot,
                $directPivot, $userRolePivot] as $table) {
                if (! Schema::hasTable($table)) {
                    throw new InvalidArgumentException("Required table {$table} missing.");
                }
            }

            $columns = ['permission_view', 'permission_create', 'permission_update', 'permission_delete'];
            foreach ($columns as $column) {
                if (! Schema::hasColumn('access_menus', $column)) {
                    throw new InvalidArgumentException("Matrix column {$column} missing.");
                }
            }

            $allOwned = ['auth.me' => true, 'owner_overview.sale_detail.view' => true];
            $activeOwned = [];
            foreach (DB::table('access_menus')->get([...$columns, 'is_active']) as $row) {
                foreach ($columns as $column) {
                    $name = trim((string) ($row->{$column} ?? ''));
                    if ($name === '') continue;
                    $allOwned[$name] = true;
                    if ((bool) $row->is_active) $activeOwned[$name] = true;
                }
            }
            foreach (FundRequestV2V7I02MatrixCatalog::chamberEntitlements() as $item) {
                $allOwned[(string) $item['approval_view']] = true;
                $allOwned[(string) $item['approval_process']] = true;
            }

            $policyExpected = array_keys(ErpFixV1I10LegacyMatrixCatalog::permissions());
            $legacyMissing = array_values(array_diff($policyExpected, array_keys($activeOwned)));
            sort($legacyMissing, SORT_STRING);
            $retired = ErpFixV1I10LegacyMatrixCatalog::RETIRED_V17_PERMISSION;
            $retiredCode = ErpFixV1I10LegacyMatrixCatalog::RETIRED_V17_MENU_CODE;
            $retiredRows = DB::table('access_menus')->where('code', $retiredCode)
                ->orWhere('permission_update', $retired)
                ->get(['code', 'permission_update', 'is_active']);
            $retiredConflict = isset($activeOwned[$retired]) || $retiredRows->contains(
                static fn ($row): bool => (string) $row->code !== $retiredCode
                    || (string) ($row->permission_update ?? '') !== $retired
                    || (bool) $row->is_active
            );

            // All web role grants remain a separate authorization source until
            // individually classified, even if their names now appear in Matrix.
            $roleEdgeQuery = DB::table($rolePivot.' as role_grants')
                ->join($permissionsTable.' as permissions', 'permissions.id', '=', 'role_grants.permission_id')
                ->join($rolesTable.' as roles', 'roles.id', '=', 'role_grants.role_id')
                ->where('permissions.guard_name', 'web');
            $nonWebRoleTotal = DB::table($rolePivot.' as role_grants')
                ->join($permissionsTable.' as permissions', 'permissions.id', '=', 'role_grants.permission_id')
                ->where('permissions.guard_name', '!=', 'web')->count();
            $webRoleTotal = (clone $roleEdgeQuery)->count();
            $webRoleUnmapped = (clone $roleEdgeQuery)
                ->whereNotIn('permissions.name', array_keys($allOwned))->count();
            $webRoleMapped = $webRoleTotal - $webRoleUnmapped;
            $roleSummary = [];
            foreach ((clone $roleEdgeQuery)->selectRaw('roles.name as role_name, roles.guard_name as role_guard, count(*) as grant_count')
                ->groupBy('roles.id', 'roles.name', 'roles.guard_name')->get() as $edge) {
                $roleKey = (string) $edge->role_guard.'|'.(string) $edge->role_name;
                $roleSummary[$roleKey] = ($roleSummary[$roleKey] ?? 0) + (int) $edge->grant_count;
            }
            ksort($roleSummary, SORT_STRING);

            $directQuery = DB::table($directPivot.' as user_grants')
                ->join($permissionsTable.' as permissions', 'permissions.id', '=', 'user_grants.permission_id')
                ->where('permissions.guard_name', 'web');
            $nonWebDirectTotal = DB::table($directPivot.' as user_grants')
                ->join($permissionsTable.' as permissions', 'permissions.id', '=', 'user_grants.permission_id')
                ->where('permissions.guard_name', '!=', 'web')->count();
            $webDirectTotal = (clone $directQuery)->count();
            $webDirectUnmapped = (clone $directQuery)
                ->whereNotIn('permissions.name', array_keys($allOwned))->count();

            $assignmentOverview = DB::table('user_access_assignments as a')
                ->leftJoin('access_roles as r', 'r.id', '=', 'a.access_role_id')
                ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
                ->selectRaw('r.code as access_role, l.code as access_level, count(*) as users_count')
                ->groupBy('r.code', 'l.code')->orderBy('r.code')->orderBy('l.code')->get()
                ->map(static fn ($row): array => [
                    'access_role' => $row->access_role ?? '(missing)',
                    'access_level' => $row->access_level ?? '(none)',
                    'assigned_users' => (int) $row->users_count,
                ])->all();

            $routeGateCounts = [
                'spatie_permission' => 0,
                'spatie_role' => 0,
                'spatie_role_or_permission' => 0,
                'permission_or_snapshot' => 0,
            ];
            $routeSamples = [];
            foreach (Route::getRoutes() as $route) {
                foreach ($route->gatherMiddleware() as $middleware) {
                    $value = strtolower(trim((string) $middleware));
                    $kind = match (true) {
                        str_starts_with($value, 'permission:') => 'spatie_permission',
                        str_starts_with($value, 'role:') => 'spatie_role',
                        str_starts_with($value, 'role_or_permission:') => 'spatie_role_or_permission',
                        str_starts_with($value, 'permission_or_snapshot:') => 'permission_or_snapshot',
                        default => null,
                    };
                    if ($kind === null) continue;
                    ++$routeGateCounts[$kind];
                    if (count($routeSamples) >= $limit) continue;
                    $routeSamples[] = [
                        'method' => implode('|', array_values(array_diff($route->methods(), ['HEAD', 'OPTIONS']))),
                        'uri' => (string) $route->uri(),
                        'gate' => $kind,
                        'permission_contract' => (string) $middleware,
                    ];
                }
            }

            $userParity = $this->userParity(trim((string) ($this->option('user-id') ?? '')));
            $blockers = [];
            if (! $guardReady) $blockers[] = 'GUARD_OR_TEAMS_CONFIG';
            if ($legacyMissing !== []) $blockers[] = 'LEGACY_MATRIX_CATALOG_UNMAPPED';
            if ($retiredConflict) $blockers[] = 'V17_RETIRED_MENU_CONFLICT';
            if ($webRoleTotal > 0) $blockers[] = 'ROLE_INHERITANCE_NEEDS_EXPLICIT_CLASSIFICATION';
            if ($nonWebRoleTotal > 0 || $nonWebDirectTotal > 0) $blockers[] = 'NON_WEB_SPATIE_GRANTS_NEED_REVIEW';
            if ($webDirectUnmapped !== 0) $blockers[] = 'NON_MATRIX_WEB_DIRECT_GRANTS';
            if (array_sum($routeGateCounts) !== 0) $blockers[] = 'UNREVIEWED_PERMISSION_ROUTE_GATES';
            if ($userParity !== null && ! $userParity['parity']) $blockers[] = 'SAMPLED_USER_MATRIX_SPATIE_DRIFT';
            // I08 live HTTP/negative tests cannot be inferred from a source/DB read.
            $blockers[] = 'I08_HTTP_NEGATIVE_TEST_EVIDENCE_NOT_VERIFIED';

            $this->line(json_encode([
                'contract' => 'ERP-FIX-V1-I11-P01',
                'mode' => 'READ_ONLY',
                'status' => 'NEEDS_PHASED_ENFORCEMENT_REVIEW',
                'production_readiness' => 'BLOCKED',
                'config' => $config,
                'active_legacy_policy_expected' => count($policyExpected),
                'active_legacy_policy_missing' => $legacyMissing,
                'retired_v17_conflict' => $retiredConflict,
                'retired_v17_historical_row_count' => $retiredRows->count(),
                'spatie_web_role_grant_edges_total' => $webRoleTotal,
                'spatie_non_web_role_grant_edges_total' => $nonWebRoleTotal,
                'spatie_web_role_grants_catalog_mapped' => $webRoleMapped,
                'spatie_web_role_grants_catalog_unmapped' => $webRoleUnmapped,
                'spatie_web_role_grants_by_role' => $roleSummary,
                'spatie_web_direct_grant_edges_total' => $webDirectTotal,
                'spatie_non_web_direct_grant_edges_total' => $nonWebDirectTotal,
                'spatie_web_direct_grants_catalog_unmapped' => $webDirectUnmapped,
                'access_role_level_assignments' => $assignmentOverview,
                'route_gate_counts' => $routeGateCounts,
                'route_gate_sample_limit' => $limit,
                'route_gate_samples' => $routeSamples,
                'selected_user_parity' => $userParity,
                'unresolved_gates' => $blockers,
                'database_writes' => 0,
                'note' => 'A route alias inventory is not proof of authorization failure. Review each route, preserve Android, and require HTTP negative tests before changing middleware or role grants.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $this->option('strict') ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('I11 READ_ONLY SAFE STOP: '.$error->getMessage());
            return self::FAILURE;
        }
    }

    private function userParity(string $userId): ?array
    {
        if ($userId === '') return null;
        if (! preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $userId)) {
            throw new InvalidArgumentException('--user-id expects one ULID, not a NISJ or username.');
        }
        $user = User::query()->find($userId);
        if (! $user) throw new InvalidArgumentException('Selected User ULID was not found.');

        $matrix = app(UserManagementService::class)->matrixPermissionNamesForUser($user);
        $web = $user->getAllPermissions()
            ->filter(static fn ($permission): bool => (string) $permission->guard_name === 'web')
            ->pluck('name')->map(static fn ($name): string => (string) $name)
            ->unique()->sort()->values()->all();
        $missing = array_values(array_diff($matrix, $web));
        $unexpected = array_values(array_diff($web, $matrix));
        sort($missing, SORT_STRING);
        sort($unexpected, SORT_STRING);

        return [
            'user_id_sha256' => hash('sha256', (string) $user->getKey()),
            'active' => (bool) $user->is_active,
            'matrix_count' => count($matrix),
            'spatie_web_effective_count' => count($web),
            'missing_in_spatie' => $missing,
            'unexpected_outside_matrix' => $unexpected,
            'parity' => $missing === [] && $unexpected === [],
        ];
    }

    private function spatieTable(string $key, string $default): string
    {
        $name = (string) config('permission.table_names.'.$key, $default);
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new InvalidArgumentException('Unsafe Spatie table identifier.');
        }
        return $name;
    }
}
