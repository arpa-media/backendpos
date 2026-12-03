<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserManagementService;
use App\Support\ErpUmV1I04HrDashboardBridge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/** Read-only by default. Scoped permission repair only after live route verification. */
final class ErpUmV1I04HrAccessCommand extends Command
{
    protected $signature = 'erp-um:i04-hf01-hr-access
        {--username=10012501000 : Existing BACKOFFICE username}
        {--apply : Create only the confirmed HR dashboard View permission and assign it to the eligible user}
        {--verify : Verify HR dashboard route and effective user permission}
        {--rollback : Revoke only the permission directly added by this patch}';

    protected $description = 'ERP UM I04 HF01: audit/repair ADMIN DEFAULT HR dashboard permission (guarded)';

    public function handle(): int
    {
        try {
            $flags = (int) $this->option('apply') + (int) $this->option('verify') + (int) $this->option('rollback');
            if ($flags > 1) {
                throw new \RuntimeException('Use only one mode: --apply, --verify, or --rollback.');
            }
            $username = trim((string) $this->option('username'));
            if ($username === '') {
                throw new \RuntimeException('Username is required.');
            }
            if ($this->option('rollback')) {
                return $this->rollback($username);
            }
            foreach (['users', 'permissions', 'roles', 'user_access_assignments', 'access_portals', 'access_menus'] as $table) {
                if (! Schema::hasTable($table)) {
                    throw new \RuntimeException("Missing required table: {$table}");
                }
            }
            $user = User::query()->where('username', $username)->first();
            if (! $user) {
                throw new \RuntimeException("User not found: {$username}");
            }
            $guard = (string) config('auth.defaults.guard', 'web');
            $access = app(UserManagementService::class)->buildSessionAccess($user);
            $allowed = ErpUmV1I04HrDashboardBridge::permissionsForSnapshot($access);
            $required = ErpUmV1I04HrDashboardBridge::requiredViewPermission();
            $portalCanView = collect($access['portals'] ?? [])->contains(static fn ($p): bool =>
                (string) ($p['code'] ?? '') === 'human-resource' && (bool) ($p['can_view'] ?? false));
            $dashboardCanView = collect($access['menus'] ?? [])->contains(static fn ($m): bool =>
                (string) ($m['path'] ?? '') === '/portal/human-resource/dashboard'
                && (string) ($m['portal_code'] ?? '') === 'human-resource'
                && (bool) ($m['can_view'] ?? false));

            $this->line('== ERP-UM I04-HF01 HR access diagnostic ==');
            $this->line('Username: '.$username);
            $this->line('Access Role: '.(string) data_get($access, 'role.code', '[none]'));
            $this->line('Access Level: '.(string) data_get($access, 'level.code', '[none]'));
            $this->line('Spatie roles: '.implode(', ', $user->getRoleNames()->all()));
            $this->line('Guard: '.$guard);
            $this->line('Route-required HR dashboard View: '.($required ?: '[unresolved / unsafe]'));
            foreach (['api/v1/backoffice/navigation-session', 'api/v1/backoffice/navigation-session/validate', 'api/v1/human-resource/dashboard'] as $uri) {
                $routes = collect(Route::getRoutes())->filter(static fn ($r) => ltrim((string) $r->uri(), '/') === $uri);
                if ($routes->isEmpty()) {
                    $this->warn('Route not registered: '.$uri);
                    continue;
                }
                foreach ($routes as $route) {
                    $this->line(implode('|', $route->methods()).' '.$uri.' | '.implode(' ; ', $route->gatherMiddleware()));
                }
            }
            $this->line('Matrix HR portal View: '.($portalCanView ? 'YES' : 'NO'));
            $this->line('Matrix HR dashboard View: '.($dashboardCanView ? 'YES' : 'NO'));
            $this->line('Safe route bridge eligible: '.($allowed ? 'YES' : 'NO'));
            $this->line('Existing named HR permissions: '.implode(', ', $user->getAllPermissions()->pluck('name')->filter(
                static fn ($p) => preg_match('/^(?:hr|human[._-]?resource)[._-]/i', (string) $p)
            )->all()));
            $effective = $required !== null && $user->can($required);
            $this->line('Spatie can(required): '.($effective ? 'YES' : 'NO'));

            if (! $user->is_active || ! $user->hasRole('admin')
                || data_get($access, 'role.code') !== 'ADMIN'
                || data_get($access, 'level.code') !== 'DEFAULT') {
                throw new \RuntimeException('User is not active ADMIN+DEFAULT. No changes allowed.');
            }
            if (! $allowed || $required === null) {
                throw new \RuntimeException('Unsafe/unknown route permission or matrix access denied. Inspect routes/Access Matrix; do not auto-grant.');
            }
            if ($this->option('verify')) {
                return $effective ? self::SUCCESS : self::FAILURE;
            }
            if (! $this->option('apply')) {
                $this->info('DRY RUN ONLY. Use --apply to grant only this verified HR dashboard View permission.');
                return self::SUCCESS;
            }
            $state = $this->statePath();
            if (is_file($state)) {
                $existing = json_decode((string) file_get_contents($state), true);
                if (($existing['username'] ?? '') === $username && ($existing['permission'] ?? '') === $required
                    && $user->can($required)) {
                    $this->info('Already applied. No duplicate grant.');
                    return self::SUCCESS;
                }
                throw new \RuntimeException('Recovery state already exists but does not match. Refusing overwrite.');
            }
            $existing = Permission::query()->where('name', $required)->where('guard_name', $guard)->first();
            $hasDirect = $user->permissions()->where('name', $required)->where('guard_name', $guard)->exists();
            $record = [
                'version' => 'ERP-UM-V1-I04-HF01',
                'username' => $username,
                'user_id' => (string) $user->getKey(),
                'permission' => $required,
                'guard' => $guard,
                'created_permission' => ! $existing,
                'direct_grant_added' => ! $hasDirect,
                'applied' => false,
                'timestamp' => now()->toIso8601String(),
            ];
            $this->saveState($record);
            $permission = $existing ?: Permission::findOrCreate($required, $guard);
            if (! $hasDirect) {
                $user->givePermissionTo($permission);
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $user->unsetRelation('permissions');
            if (! $user->can($required)) {
                throw new \RuntimeException('Direct grant not effective. State retained for safe recovery.');
            }
            $record['applied'] = true;
            $this->saveState($record);
            $this->info('PASS: only '.$required.' granted for '.$username.'. Logout/login to refresh Backoffice session.');
            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('ERP-UM I04-HF01: '.$error->getMessage());
            return self::FAILURE;
        }
    }

    private function statePath(): string
    {
        return storage_path('app/erp-um-v1-i04-hf01/recovery.json');
    }

    private function saveState(array $data): void
    {
        $path = $this->statePath();
        if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0700, true) && ! is_dir(dirname($path))) {
            throw new \RuntimeException('Cannot create recovery state directory.');
        }
        $temp = $path.'.tmp-'.Str::random(10);
        if (file_put_contents($temp, json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new \RuntimeException('Unable to write recovery state.');
        }
        if (! rename($temp, $path)) {
            @unlink($temp);
            throw new \RuntimeException('Unable to atomically save recovery state.');
        }
    }

    private function rollback(string $username): int
    {
        $path = $this->statePath();
        if (! is_file($path)) {
            $this->info('No DB state: no grant was recorded by this patch.');
            return self::SUCCESS;
        }
        $state = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (($state['version'] ?? '') !== 'ERP-UM-V1-I04-HF01' || ($state['username'] ?? '') !== $username) {
            throw new \RuntimeException('Recovery state mismatch. Nothing revoked.');
        }
        $user = User::query()->whereKey($state['user_id'])->where('username', $username)->first();
        if (! $user) {
            throw new \RuntimeException('User identity changed. Nothing revoked.');
        }
        $name = (string) $state['permission'];
        $guard = (string) $state['guard'];
        $direct = $user->permissions()->where('name', $name)->where('guard_name', $guard)->first();
        if ($state['direct_grant_added'] && $direct) {
            $user->revokePermissionTo($direct);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $archive = $path.'.rolled-back-'.date('YmdHis');
        if (! rename($path, $archive)) {
            throw new \RuntimeException('Could not archive DB recovery state.');
        }
        $this->info('Only this patch direct grant was revoked (if added). Existing permissions untouched.');
        $this->warn('Permission catalog row, if created, was intentionally retained for safety.');
        return self::SUCCESS;
    }
}
