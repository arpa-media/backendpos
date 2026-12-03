<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\UserManagementCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * Read-only audit by default. Any opt-in repair adds direct permission pivots
 * for ONE user and ONLY auth.me and User Management access already approved by
 * the exact ADMIN/DEFAULT matrix. Does not alter funding/approvals/role pivots.
 * Do not execute through HTTP or login/bootstrap.
 */
final class ErpUmV1I04Hf04PermissionAuditCommand extends Command
{
    protected $signature = 'erp-um:i04-hf04-permission-audit
        {--apply : Opt-in narrowly scoped reconciliation after all safety gates pass}
        {--verify : Verify HR and User Management route permission coverage without writing}
        {--rollback : Revoke ONLY direct pivots created by HF04 according to its journal}';

    protected $description = 'ERP-UM HF04: inspect route/guard/matrix and protect Fund Request grants';

    private const VERSION = 'ERP-UM-V1-I04-HF04';
    private const USERNAME = '10012501000';
    private const ALLOWLIST = ['auth.me', 'user_management.view', 'user_management.edit'];
    private const HR_ROUTE = 'api/v1/human-resource/dashboard';

    public function handle(): int
    {
        try {
            $modeCount = (int) $this->option('apply') + (int) $this->option('verify') + (int) $this->option('rollback');
            if ($modeCount > 1) {
                throw new \RuntimeException('Select exactly one of --apply, --verify, --rollback.');
            }
            $this->assertSchema();
            $user = User::query()->where('username', self::USERNAME)->firstOrFail();
            if ($this->option('rollback')) {
                return $this->rollbackOwned($user);
            }
            $data = $this->inspect($user);
            $this->printReport($data);
            if ($this->option('verify')) {
                if (!$data['target_safe'] || count($data['missing']) > 0) {
                    throw new \RuntimeException('VERIFY FAIL: required target permissions not effective, or route/matrix safety failed.');
                }
                $this->info('VERIFY PASS: target permissions effective. Browser HTTP 403 must still be checked per request.');
                return self::SUCCESS;
            }
            if (!$this->option('apply')) {
                $this->info('READ ONLY: no writes to any database table.');
                return self::SUCCESS;
            }
            if (!$data['target_safe']) {
                throw new \RuntimeException('Safety gate failed. No role, permission, or Access Matrix changes made.');
            }
            if (is_file($this->journalPath())) {
                $saved = $this->readJournal();
                if (($saved['version'] ?? '') === self::VERSION && ($saved['user_id'] ?? '') === (string) $user->getKey()) {
                    $this->warn('HF04 journal already exists: no second apply. Run --verify or --rollback.');
                    return self::SUCCESS;
                }
                throw new \RuntimeException('Journal conflict: refusing any changes.');
            }
            if (!$data['missing']) {
                $this->info('ALREADY EFFECTIVE: no writes necessary. HTTP error likely belongs to another endpoint.');
                return self::SUCCESS;
            }

            $owned = [];
            DB::transaction(function () use ($user, $data, &$owned): void {
                $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
                $current = $this->inspect($locked);
                if (!$current['target_safe'] || $current['protected_hash'] !== $data['protected_hash']
                    || $current['role_key'] !== $data['role_key'] || $current['required'] !== $data['required']) {
                    throw new \RuntimeException('Target context changed since preflight. Aborted.');
                }
                $missing = $current['missing'];
                foreach ($missing as $name) {
                    if (!in_array($name, self::ALLOWLIST, true)) {
                        throw new \RuntimeException('Permission not allowlisted. Aborted.');
                    }
                }
                foreach ($missing as $name) {
                    $permission = Permission::query()->where('guard_name', 'web')->where('name', $name)->firstOrFail();
                    if ($locked->permissions()->where('permissions.id', $permission->getKey())->exists()) {
                        throw new \RuntimeException('Permission already directly granted but ineffective. Aborted.');
                    }
                    $owned[] = ['name' => $name, 'id' => (string) $permission->getKey()];
                }
                // The journal records ONLY pivots we add. Pre-existing HF03 auth.me
                // cannot be revoked by HF04 rollback.
                $this->writeJournal([
                    'version' => self::VERSION,
                    'user_id' => (string) $locked->getKey(),
                    'username' => self::USERNAME,
                    'role_key' => $current['role_key'],
                    'protected_hash' => $current['protected_hash'],
                    'created_at' => now()->toIso8601String(),
                    'owned' => $owned,
                ]);
                foreach ($owned as $row) {
                    $permission = Permission::query()->whereKey($row['id'])->where('guard_name', 'web')->firstOrFail();
                    $locked->givePermissionTo($permission);
                }
                if ($this->protectedHash($locked) !== $current['protected_hash']) {
                    throw new \RuntimeException('Protected Fund Request/other role & matrix fingerprint changed. Transaction aborted.');
                }
            }, 3);

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $after = $this->inspect($user->fresh());
            if ($after['protected_hash'] !== $data['protected_hash'] || count($after['missing']) > 0) {
                throw new \RuntimeException('Post-apply verification failed. Journal retained: use --rollback.');
            }
            $this->info('APPLY PASS: direct permissions added only to '.self::USERNAME.': '.implode(', ', array_column($owned, 'name')));
            $this->info('Role pivots, role grants, Access Matrix and Fund Request / Reimburse permissions untouched.');
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error(self::VERSION.': '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function assertSchema(): void
    {
        foreach (['users','roles','permissions','model_has_roles','model_has_permissions','role_has_permissions',
            'access_roles','access_levels','user_access_assignments','access_portals','access_menus',
            'access_role_portal_permissions','access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new \RuntimeException('Missing table: '.$table);
            }
        }
        if ((string) config('auth.defaults.guard') !== 'web' || (bool) config('permission.teams', false)) {
            throw new \RuntimeException('Expected default guard web and Spatie teams=false. No writes.');
        }
    }

    /** @return array<string,mixed> */
    private function inspect(User $user): array
    {
        $assignment = DB::table('user_access_assignments')->where('user_id', $user->getKey())->first();
        $role = $assignment ? DB::table('access_roles')->where('id', $assignment->access_role_id)->first() : null;
        $level = $assignment ? DB::table('access_levels')->where('id', $assignment->access_level_id)->first() : null;
        $portal = DB::table('access_portals')->where('code', 'human-resource')->first();
        $dashboard = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'hr-dashboard')->where('path', '/portal/human-resource/dashboard')->first() : null;
        $um = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('path', '/user-management')->where('code', 'hr-user-management')->first() : null;
        $roleRows = $user->roles()->get(['roles.id','roles.name','roles.guard_name']);
        $roleKey = $roleRows->map(fn ($r) => $r->id.':'.$r->guard_name)->sort()->implode('|');
        $hrPerm = $this->routeDetails(self::HR_ROUTE, 'GET');
        $umRoutes = $this->routesByPrefix('api/v1/user-management/');
        $umGetRoutes = array_values(array_filter($umRoutes, fn ($r) => in_array('GET', $r['methods'], true)));
        $umRequired = [];
        foreach ($umGetRoutes as $r) {
            foreach ($r['required'] as $name) {
                if (str_starts_with($name, 'user_management.')) {
                    $umRequired[] = $name;
                }
            }
        }
        $umRequired = array_values(array_unique($umRequired));
        sort($umRequired);
        $hrRoleView = $this->matrixValue('access_role_portal_permissions', 'portal_id', $portal?->id, $role?->id, $level?->id, 'can_view');
        $dashboardView = $this->matrixValue('access_role_menu_permissions', 'menu_id', $dashboard?->id, $role?->id, $level?->id, 'can_view');
        $umView = $this->matrixValue('access_role_menu_permissions', 'menu_id', $um?->id, $role?->id, $level?->id, 'can_view');
        $umEdit = $this->matrixValue('access_role_menu_permissions', 'menu_id', $um?->id, $role?->id, $level?->id, 'can_edit');
        $isLegacyAdmin = $roleRows->count() === 1 && (string) $roleRows->first()->name === 'admin'
            && (string) $roleRows->first()->guard_name === 'sanctum';
        $isAdminDefault = $user->is_active && $role?->code === 'ADMIN' && $level?->code === 'DEFAULT'
            && strtolower((string) ($role?->spatie_role_name ?? '')) === 'admin';
        $catalog = UserManagementCatalog::permissions();
        $required = ['auth.me', 'user_management.view'];
        if (in_array('user_management.edit', $umRequired, true)) {
            $required[] = 'user_management.edit';
        }
        $required = array_values(array_unique($required));
        $permExist = [];
        $effective = [];
        $direct = [];
        foreach (self::ALLOWLIST as $name) {
            $permission = Permission::query()->where('name', $name)->where('guard_name', 'web')->first();
            $permExist[$name] = $permission !== null;
            $effective[$name] = (bool) $user->fresh()->can($name);
            $direct[$name] = $permission && $user->permissions()->where('permissions.id', $permission->getKey())->exists();
        }
        $routeOk = count($hrPerm) === 1 && $hrPerm[0]['required'] === ['auth.me']
            && in_array('auth:sanctum', $hrPerm[0]['middleware'], true);
        $validUmRouteNames = count($umGetRoutes) > 0;
        foreach ($umGetRoutes as $row) {
            if (count(array_diff($row['required'], self::ALLOWLIST)) > 0) {
                $validUmRouteNames = false;
            }
        }
        $targetSafe = $isAdminDefault && $isLegacyAdmin && $hrRoleView && $dashboardView && $umView
            && $routeOk && $validUmRouteNames
            && (string) ($um?->permission_view ?? '') === 'user_management.view'
            && (string) ($um?->permission_update ?? '') === 'user_management.edit'
            && (!in_array('user_management.edit', $required, true) || $umEdit)
            && count(array_diff($required, $catalog)) === 0;
        foreach ($required as $name) {
            if (!$permExist[$name]) {
                $targetSafe = false;
            }
        }
        return [
            'user_id' => (string) $user->getKey(), 'role' => $role?->code ?? '[none]', 'level' => $level?->code ?? '[none]',
            'roles' => $roleRows->map(fn ($r) => $r->name.' ('.$r->guard_name.', id='.$r->id.')')->all(),
            'role_key' => $roleKey, 'hr_portal_view' => $hrRoleView, 'hr_dashboard_view' => $dashboardView,
            'um_view' => $umView, 'um_edit' => $umEdit,
            'hr_route' => $hrPerm, 'um_routes' => $umRoutes, 'um_get_required' => $umRequired,
            'perm_exists' => $permExist, 'direct' => $direct, 'effective' => $effective,
            'required' => $required,
            'missing' => array_values(array_filter($required, fn ($name) => !$effective[$name])),
            'target_safe' => (bool) $targetSafe,
            'protected_hash' => $this->protectedHash($user),
            'other_route_summary' => $this->otherRouteSummary(),
            'target_route_denials' => $this->targetRouteDenials($user),
            'finance_grants' => $this->financeGrantSummary($user),
        ];
    }

    private function matrixValue(string $table, string $entityField, ?string $entityId, ?string $roleId, ?string $levelId, string $column): bool
    {
        if (!$entityId || !$roleId) return false;
        $base = DB::table($table)->where('access_role_id', $roleId)->where($entityField, $entityId);
        $exactRows = $levelId ? (clone $base)->where('access_level_id', $levelId)->get() : collect();
        $baseRows = (clone $base)->whereNull('access_level_id')->get();
        if ($exactRows->count() > 1 || $baseRows->count() > 1) {
            throw new \RuntimeException('Duplicate Access Matrix rows for '.$table.' '.$entityId);
        }
        $selected = $exactRows->first() ?: $baseRows->first();
        return (bool) ($selected->{$column} ?? false);
    }

    /** @return array<int,array<string,mixed>> */
    private function routeDetails(string $uri, string $method = 'GET'): array
    {
        $result = [];
        foreach (Route::getRoutes() as $route) {
            if (trim((string) $route->uri(), '/') !== $uri || !in_array($method, $route->methods(), true)) continue;
            $middleware = array_values(array_map('strval', $route->gatherMiddleware()));
            $result[] = $this->formatRoute($route, $middleware);
        }
        return $result;
    }

    private function routesByPrefix(string $prefix): array
    {
        $items = [];
        foreach (Route::getRoutes() as $route) {
            if (!str_starts_with(trim((string) $route->uri(), '/'), $prefix)) continue;
            $items[] = $this->formatRoute($route, array_values(array_map('strval', $route->gatherMiddleware())));
        }
        usort($items, fn ($a, $b) => strcmp($a['uri'].'|'.implode(',', $a['methods']), $b['uri'].'|'.implode(',', $b['methods'])));
        return $items;
    }

    private function formatRoute($route, array $middleware): array
    {
        $permissions = [];
        foreach ($middleware as $m) {
            if (!str_starts_with($m, 'permission:') && !str_starts_with($m, 'permission_or_snapshot:')) continue;
            $parts = explode(':', $m, 2);
            $parts = explode(',', $parts[1]);
            foreach (explode('|', $parts[0]) as $name) {
                $name = trim($name);
                if ($name !== '') $permissions[] = $name;
            }
        }
        return ['methods' => array_values(array_filter($route->methods(), fn ($m) => $m !== 'HEAD')),
            'uri' => trim((string) $route->uri(), '/'), 'middleware' => $middleware,
            'required' => array_values(array_unique($permissions))];
    }

    /** Read-only hints: Spatie permission middleware on HR/chamber/UM GET routes. */
    private function targetRouteDenials(User $user): array
    {
        $issues = [];
        foreach (Route::getRoutes() as $route) {
            if (!in_array('GET', $route->methods(), true)) continue;
            $uri = strtolower(trim((string) $route->uri(), '/'));
            if (!str_contains($uri, 'human-resource') && !str_contains($uri, 'user-management')
                && !(str_contains($uri, 'backoffice') && (str_contains($uri, 'navigation') || str_contains($uri, 'chamber')))) {
                continue;
            }
            $formatted = $this->formatRoute($route, array_values(array_map('strval', $route->gatherMiddleware())));
            $spatieRequired = [];
            foreach ($formatted['middleware'] as $middleware) {
                if (!str_starts_with((string) $middleware, 'permission:')) continue;
                $names = explode(',', substr((string) $middleware, strlen('permission:')));
                foreach (explode('|', $names[0]) as $name) {
                    $name = trim($name);
                    if ($name !== '') $spatieRequired[] = $name;
                }
            }
            $spatieRequired = array_values(array_unique($spatieRequired));
            if (!$spatieRequired || count(array_filter($spatieRequired, fn ($name) => $user->can($name))) > 0) continue;
            $issues[] = ['uri' => $formatted['uri'], 'required' => $spatieRequired];
        }
        return $issues;
    }

    private function financeGrantSummary(User $user): array
    {
        $names = $user->getAllPermissions()->pluck('name')
            ->filter(fn ($name) => preg_match('/fund|reimburse|approval|finance|purchasing|executive|general_affair|\bga[._]/i', (string) $name))
            ->unique()->sort()->values()->all();
        return ['count' => count($names), 'names' => $names];
    }

    private function otherRouteSummary(): array
    {
        $count = ['all' => 0, 'human-resource' => 0, 'user-management' => 0, 'fund-request/reimburse' => 0];
        $fundPermissionNames = [];
        foreach (Route::getRoutes() as $route) {
            $count['all']++;
            $uri = strtolower((string) $route->uri());
            if (str_contains($uri, 'human-resource')) $count['human-resource']++;
            if (str_contains($uri, 'user-management')) $count['user-management']++;
            if (str_contains($uri, 'fund-request') || str_contains($uri, 'reimburse')) {
                $count['fund-request/reimburse']++;
                $line = $this->formatRoute($route, array_values(array_map('strval', $route->gatherMiddleware())));
                foreach ($line['required'] as $name) $fundPermissionNames[] = $name;
            }
        }
        $fundPermissionNames = array_values(array_unique($fundPermissionNames));
        sort($fundPermissionNames);
        return ['counts' => $count, 'fund_route_permissions' => $fundPermissionNames];
    }

    /** Hash only other grants, assignments and all exact/base matrix rows for this role.
     *  Target allowlist grants are excluded so that after-apply hash must match.
     */
    private function protectedHash(User $user): string
    {
        $assignment = DB::table('user_access_assignments')->where('user_id', $user->getKey())->first();
        $permissions = DB::table('model_has_permissions as mhp')->join('permissions as p','p.id','=','mhp.permission_id')
            ->where('mhp.model_id', $user->getKey())->where('mhp.model_type', $user->getMorphClass())
            ->select('p.id','p.name','p.guard_name')->orderBy('p.id')->get()
            ->filter(fn ($p) => !((string) $p->guard_name === 'web'
                && in_array((string) $p->name, self::ALLOWLIST, true)))->values()->all();
        $roles = DB::table('model_has_roles')->where('model_id', $user->getKey())
            ->where('model_type', $user->getMorphClass())->orderBy('role_id')->get()->all();
        $roleIds = array_map(fn ($row) => $row->role_id, $roles);
        $roleGrants = $roleIds ? DB::table('role_has_permissions')->whereIn('role_id', $roleIds)
            ->orderBy('role_id')->orderBy('permission_id')->get()->all() : [];
        $data = ['roles' => $roles, 'other_permissions' => $permissions, 'role_grants' => $roleGrants];
        if ($assignment) {
            foreach (['access_role_portal_permissions','access_role_menu_permissions'] as $table) {
                $data[$table] = DB::table($table)->where('access_role_id', $assignment->access_role_id)
                    ->where(fn ($q) => $q->whereNull('access_level_id')->orWhere('access_level_id', $assignment->access_level_id))
                    ->orderBy('id')->get()->all();
            }
        }
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function printReport(array $data): void
    {
        $this->line('=== ERP-UM V1 I04-HF04 FULL PERMISSION READ-ONLY AUDIT ===');
        $this->line('Target: '.self::USERNAME.' / '.$data['user_id'].' | Access: '.$data['role'].' + '.$data['level']);
        $this->line('Spatie roles: '.implode(', ', $data['roles']));
        $this->line('Matrix: HR Portal / HR Dashboard / UM View / UM Edit: '.implode(' / ',
            array_map(fn ($key) => $data[$key] ? 'YES' : 'NO', ['hr_portal_view','hr_dashboard_view','um_view','um_edit'])));
        foreach (self::ALLOWLIST as $name) {
            $this->line('  '.$name.' [web] exists='.($data['perm_exists'][$name] ? 'YES' : 'NO')
                .' direct='.($data['direct'][$name] ? 'YES' : 'NO')
                .' effective_can='.($data['effective'][$name] ? 'YES' : 'NO'));
        }
        $this->line('HR dashboard route: '.json_encode($data['hr_route'], JSON_UNESCAPED_SLASHES));
        $this->line('User Management API routes and requirements:');
        foreach (array_slice($data['um_routes'], 0, 80) as $r) {
            $this->line('  '.implode('|', $r['methods']).' '.$r['uri'].' [permission='.implode('|', $r['required']).']');
        }
        if (count($data['um_routes']) > 80) $this->warn('  ... '.(count($data['um_routes']) - 80).' more routes omitted.');
        $this->line('Other route scope counts: '.json_encode($data['other_route_summary']['counts']));
        $this->line('Fund Request/Reimburse route permission names (READ-ONLY): '.implode(', ', $data['other_route_summary']['fund_route_permissions']));
        $this->line('Fund/Finance/Approval effective grants: '.$data['finance_grants']['count']);
        $this->line('  Names: '.implode(', ', $data['finance_grants']['names']));
        $this->line('Potential failing HR/UM/chamber GET routes (Spatie only):');
        foreach (array_slice($data['target_route_denials'], 0, 60) as $row) {
            $this->line('  GET '.$row['uri'].' -> '.implode('|', $row['required']));
        }
        if (count($data['target_route_denials']) > 60) $this->warn('  ...more matches omitted');
        $this->line('Protected role/matrix/other-permission SHA256: '.$data['protected_hash']);
        $this->line('Required for scoped target: '.implode(', ', $data['required']));
        $this->line('Missing effective grants: '.($data['missing'] ? implode(', ', $data['missing']) : '[none]'));
        $this->line('Safe targeted repair eligible: '.($data['target_safe'] ? 'YES' : 'NO'));
        $this->warn('A browser 403 on a different URL cannot be resolved from this CLI audit alone. Check Network -> failing Request URL.');
    }

    private function journalPath(): string
    {
        return storage_path('app/erp-um-v1-i04-hf04/repair-'.self::USERNAME.'.json');
    }

    private function readJournal(): array
    {
        $data = json_decode((string) file_get_contents($this->journalPath()), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new \RuntimeException('Journal JSON invalid. No writes.');
        return $data;
    }

    private function writeJournal(array $data): void
    {
        $file = $this->journalPath();
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0700, true) && !is_dir(dirname($file))) {
            throw new \RuntimeException('Cannot create journal directory.');
        }
        $temp = $file.'.tmp-'.Str::random(8);
        if (file_put_contents($temp, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX) === false
            || !rename($temp, $file)) {
            @unlink($temp);
            throw new \RuntimeException('Failed writing journal. No writes permitted.');
        }
    }

    private function rollbackOwned(User $user): int
    {
        if (!is_file($this->journalPath())) {
            $this->info('No HF04 owned database changes to roll back.');
            return self::SUCCESS;
        }
        $journal = $this->readJournal();
        if (($journal['version'] ?? '') !== self::VERSION || ($journal['user_id'] ?? '') !== (string) $user->getKey()) {
            throw new \RuntimeException('Journal mismatch. No writes.');
        }
        if ($this->protectedHash($user) !== ($journal['protected_hash'] ?? '')) {
            throw new \RuntimeException('Protected role/matrix/Fund Request data changed; manual review before rollback. No writes.');
        }
        DB::transaction(function () use ($user, $journal): void {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            foreach ($journal['owned'] ?? [] as $row) {
                if (!in_array((string) ($row['name'] ?? ''), self::ALLOWLIST, true)) {
                    throw new \RuntimeException('Journal contains non-allowlisted name.');
                }
                $permission = Permission::query()->where('id', $row['id'])->where('name', $row['name'])
                    ->where('guard_name', 'web')->firstOrFail();
                if ($locked->permissions()->where('permissions.id', $permission->getKey())->exists()) {
                    $locked->revokePermissionTo($permission);
                }
            }
            if ($this->protectedHash($locked) !== ($journal['protected_hash'] ?? '')) {
                throw new \RuntimeException('Protected fingerprint changed during rollback.');
            }
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $archive = $this->journalPath().'.rolled-back-'.date('YmdHis').'-'.Str::random(4);
        if (!rename($this->journalPath(), $archive)) {
            throw new \RuntimeException('Permission pivots rolled back, but journal archiving failed. Do not repeat blindly.');
        }
        $this->info('ROLLBACK PASS: only HF04 owned target direct grants revoked; previous HF03 and all matrix/roles preserved.');
        return self::SUCCESS;
    }
}
