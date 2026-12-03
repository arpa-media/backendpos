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
 * ERP-UM-V1-I04-HF02: strictly scoped repair for the existing auth.me route guard.
 * Default is read-only. Does NOT bypass Spatie, mutate HR policy, or alter shared roles.
 */
final class ErpUmV1I04Hf02AuthMeRecoveryCommand extends Command
{
    protected $signature = 'erp-um:i04-hf02-auth-me
        {--username=10012501000 : Username to diagnose}
        {--apply : Repair canonical auth.me for the eligible user only}
        {--verify : Fail unless route and effective Spatie access are correct}
        {--rollback : Revoke only the direct grant recorded by this patch}';

    protected $description = 'ERP UM I04 HF02: diagnose/repair missing auth.me for approved ADMIN DEFAULT HR dashboard';

    private const VERSION = 'ERP-UM-V1-I04-HF02';
    private const PERMISSION = 'auth.me';
    private const ROUTE_URI = 'api/v1/human-resource/dashboard';

    public function handle(): int
    {
        try {
            $modeCount = (int) $this->option('apply') + (int) $this->option('verify') + (int) $this->option('rollback');
            if ($modeCount > 1) {
                throw new \RuntimeException('Select one of --apply, --verify, or --rollback.');
            }
            $username = trim((string) $this->option('username'));
            if ($username === '') {
                throw new \RuntimeException('Username cannot be empty.');
            }
            if ($this->option('rollback')) {
                return $this->rollbackGrant($username);
            }
            $guard = (string) config('auth.defaults.guard', 'web');
            foreach (['users', 'roles', 'permissions', 'model_has_permissions', 'access_roles', 'access_levels',
                'user_access_assignments', 'access_portals', 'access_menus',
                'access_role_portal_permissions', 'access_role_menu_permissions'] as $table) {
                if (! Schema::hasTable($table)) {
                    throw new \RuntimeException('Missing table: '.$table);
                }
            }
            $user = User::query()->where('username', $username)->first();
            if (! $user) {
                throw new \RuntimeException('No such username: '.$username);
            }
            $route = $this->matchingDashboardRoute();
            $routeOkay = $route !== null && $this->routeHasExactAuthMe($route);
            $access = $this->matrixAccess($user);
            $roleOkay = (bool) $user->is_active
                && $user->hasRole('admin', $guard)
                && $access['role'] === 'ADMIN' && $access['level'] === 'DEFAULT'
                && $access['spatie'] === 'admin';
            $matrixOkay = $access['portal_view'] && $access['dashboard_view'];
            $catalogOkay = in_array(self::PERMISSION, UserManagementCatalog::permissions(), true);
            $permission = Permission::query()->where('name', self::PERMISSION)->where('guard_name', $guard)->first();
            $effective = $user->can(self::PERMISSION);
            $direct = $permission !== null && $user->permissions()->where('permissions.id', $permission->getKey())->exists();

            $this->line('== ERP-UM V1 I04-HF02 auth.me diagnostic ==');
            $this->line('Username: '.$username.' | id: '.$user->getKey());
            $this->line('Guard: '.$guard.' | role: '.$access['role'].' | level: '.$access['level']);
            $this->line('Spatie admin/web: '.($roleOkay ? 'YES' : 'NO'));
            $this->line('HR portal Matrix View: '.($access['portal_view'] ? 'YES' : 'NO'));
            $this->line('HR dashboard Matrix View: '.($access['dashboard_view'] ? 'YES' : 'NO'));
            $this->line('Exact GET route permission:auth.me: '.($routeOkay ? 'YES' : 'NO'));
            if ($route !== null) {
                $this->line('Route middleware: '.implode(' ; ', $route->gatherMiddleware()));
            }
            $this->line('auth.me in canonical catalog: '.($catalogOkay ? 'YES' : 'NO'));
            $this->line('auth.me permission row for '.$guard.': '.($permission ? 'YES' : 'NO'));
            $this->line('Direct auth.me grant: '.($direct ? 'YES' : 'NO'));
            $this->line('User can(auth.me): '.($effective ? 'YES' : 'NO'));
            $this->line('Other navigation-session routes are not required by this repair.');

            if ($guard !== 'web' || ! $roleOkay || ! $matrixOkay || ! $routeOkay || ! $catalogOkay) {
                throw new \RuntimeException('Safety gates failed. No writes; inspect role/level/matrix/route/guard.');
            }
            if ($this->option('verify')) {
                if (! $effective) {
                    throw new \RuntimeException('Spatie auth.me is not effective yet. Run guarded --apply if appropriate.');
                }
                $this->info('VERIFY PASS: eligible user can(auth.me).');
                return self::SUCCESS;
            }
            if (! $this->option('apply')) {
                $this->info('DRY RUN. No database changes.');
                $this->line($effective ? 'Already authorized; no repair needed.' : 'Eligible for a narrow auth.me repair only.');
                return self::SUCCESS;
            }
            $statePath = $this->statePath();
            if (is_file($statePath)) {
                $state = $this->readState($statePath);
                if (($state['version'] ?? '') === self::VERSION
                    && ($state['username'] ?? '') === $username
                    && ($state['user_id'] ?? '') === (string) $user->getKey()
                    && ($state['guard'] ?? '') === $guard && $effective) {
                    $this->info('Already applied, no duplicate grant.');
                    return self::SUCCESS;
                }
                throw new \RuntimeException('Existing recovery state does not match effective grant; investigate or explicitly rollback.');
            }
            if ($effective) {
                $this->info('Already effective; no writes performed.');
                return self::SUCCESS;
            }

            $state = [
                'version' => self::VERSION,
                'username' => $username,
                'user_id' => (string) $user->getKey(),
                'guard' => $guard,
                'permission' => self::PERMISSION,
                'created_permission' => ! (bool) $permission,
                'direct_grant_added' => ! $direct,
                'applied' => false,
                'created_at' => now()->toIso8601String(),
            ];
            // Journal intent BEFORE writes so a partial failure remains recoverable.
            $this->writeState($state);
            $permission = $permission ?: Permission::findOrCreate(self::PERMISSION, $guard);
            if (! $direct) {
                $user->givePermissionTo($permission);
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $fresh = $user->fresh();
            if (! $fresh || ! $fresh->can(self::PERMISSION)) {
                throw new \RuntimeException('Grant not effective; recovery journal retained for --rollback.');
            }
            $state['applied'] = true;
            $this->writeState($state);
            $this->info('APPLY PASS: auth.me is effective only for the targeted user. Logout/login before retesting.');
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error(self::VERSION.': '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function matchingDashboardRoute(): ?\Illuminate\Routing\Route
    {
        $matching = collect(Route::getRoutes())->filter(static fn ($route): bool =>
            ltrim((string) $route->uri(), '/') === self::ROUTE_URI
            && in_array('GET', $route->methods(), true));
        return $matching->count() === 1 ? $matching->first() : null;
    }

    private function routeHasExactAuthMe(\Illuminate\Routing\Route $route): bool
    {
        $middleware = collect($route->gatherMiddleware())->map(static fn ($entry): string => trim((string) $entry));
        $permissions = $middleware->filter(static fn ($entry): bool =>
            preg_match('/^(?:permission:|Spatie\\\\Permission\\\\Middleware\\\\PermissionMiddleware:)/i', $entry) === 1)->values();
        // Exactly one permission middleware; no OR chain, no unrelated write permissions.
        if ($permissions->count() !== 1) {
            return false;
        }
        $entry = (string) $permissions->first();
        if (! in_array($entry, ['permission:auth.me', 'permission:auth.me,web'], true)) {
            return false;
        }
        return $middleware->contains('auth:sanctum');
    }

    /** Read-only effective role+level Access Matrix lookup; no ensureMastersReady()/buildSessionAccess() writes. */
    private function matrixAccess(User $user): array
    {
        $a = DB::table('user_access_assignments')->where('user_id', $user->getKey())->first();
        if (! $a) {
            return ['role' => '[none]', 'level' => '[none]', 'spatie' => '', 'portal_view' => false, 'dashboard_view' => false];
        }
        $r = DB::table('access_roles')->where('id', $a->access_role_id)->first();
        $l = DB::table('access_levels')->where('id', $a->access_level_id)->first();
        $portal = DB::table('access_portals')->where('code', 'human-resource')->first();
        $menu = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'hr-dashboard')->where('path', '/portal/human-resource/dashboard')->first() : null;
        $roleId = $r?->id;
        $levelId = $l?->id;
        return [
            'role' => (string) ($r?->code ?? '[none]'),
            'level' => (string) ($l?->code ?? '[none]'),
            'spatie' => strtolower((string) ($r?->spatie_role_name ?? '')),
            'portal_view' => $portal && $roleId && (bool) ($portal->is_active ?? false)
                && $this->matrixRowCanView('access_role_portal_permissions', 'portal_id', $portal->id, $roleId, $levelId),
            'dashboard_view' => $menu && $roleId && (bool) ($menu->is_active ?? false)
                && $this->matrixRowCanView('access_role_menu_permissions', 'menu_id', $menu->id, $roleId, $levelId),
        ];
    }

    private function matrixRowCanView(string $table, string $entityKey, string $entityId, string $roleId, ?string $levelId): bool
    {
        $query = DB::table($table)->where('access_role_id', $roleId)->where($entityKey, $entityId);
        $exact = $levelId ? (clone $query)->where('access_level_id', $levelId)->first() : null;
        $row = $exact ?: (clone $query)->whereNull('access_level_id')->first();
        return (bool) ($row?->can_view ?? false);
    }

    private function statePath(): string
    {
        return storage_path('app/erp-um-v1-i04-hf02/state.json');
    }

    private function readState(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new \RuntimeException('Corrupt state file.');
        }
        return $decoded;
    }

    private function writeState(array $state): void
    {
        $path = $this->statePath();
        if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0700, true) && ! is_dir(dirname($path))) {
            throw new \RuntimeException('Could not create recovery state directory.');
        }
        $tmp = $path.'.tmp-'.Str::random(8);
        if (file_put_contents($tmp, json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), LOCK_EX) === false
            || ! rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('Failed to atomically save recovery state.');
        }
    }

    private function rollbackGrant(string $username): int
    {
        $path = $this->statePath();
        if (! is_file($path)) {
            $this->info('Nothing to rollback: no HF02 database grant journal.');
            return self::SUCCESS;
        }
        $state = $this->readState($path);
        if (($state['version'] ?? '') !== self::VERSION
            || ($state['username'] ?? '') !== $username
            || ($state['permission'] ?? '') !== self::PERMISSION
            || ($state['guard'] ?? '') !== 'web') {
            throw new \RuntimeException('Unexpected state data; refusing rollback.');
        }
        $user = User::query()->whereKey($state['user_id'])->where('username', $username)->first();
        if (! $user) {
            throw new \RuntimeException('User identity changed; refusing rollback.');
        }
        $permission = Permission::query()->where('name', self::PERMISSION)->where('guard_name', 'web')->first();
        if (! empty($state['direct_grant_added']) && $permission
            && $user->permissions()->where('permissions.id', $permission->getKey())->exists()) {
            $user->revokePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        if (! rename($path, $path.'.rolled-back-'.date('YmdHis').'-'.Str::random(4))) {
            throw new \RuntimeException('Unable to archive recovery state.');
        }
        $this->info('ROLLBACK PASS: revoked only the direct grant recorded by HF02.');
        $this->warn('Canonical permission row was retained to avoid breaking other users.');
        return self::SUCCESS;
    }
}
