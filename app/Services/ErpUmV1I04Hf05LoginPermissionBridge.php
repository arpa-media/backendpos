<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Scoped, opt-in compatibility bridge for ONE legacy admin/sanctum subject.
 * All authorization decisions still come from the exact role+level Access Matrix.
 * Neither Access Matrix nor role/approval/fund-request grants are modified here.
 */
final class ErpUmV1I04Hf05LoginPermissionBridge
{
    private const USER_ID = '01kg6rt6kv68rnxs3mnjy7a6cf';
    private const USERNAME = '10012501000';
    private const ALLOWED = ['auth.me', 'user_management.view', 'user_management.edit'];

    public function armFile(): string
    {
        return storage_path('app/private/erp-um-v1-i04-hf05-armed.json');
    }

    /** @return array<string,mixed> */
    public function inspect(User $user): array
    {
        $report = ['eligible' => false, 'reason' => 'not_target', 'required' => [], 'permissions' => [],
            'direct' => [], 'effective' => [], 'scope_hash' => '', 'other_grants_hash' => ''];
        if ((string) $user->getKey() !== self::USER_ID || (string) $user->username !== self::USERNAME || !(bool) $user->is_active) {
            return $report;
        }
        if ((string) config('auth.defaults.guard', 'web') !== 'web' || (bool) config('permission.teams', false)) {
            $report['reason'] = 'unsupported_guard_or_teams';
            return $report;
        }
        $rows = $user->roles()->get(['roles.id', 'roles.name', 'roles.guard_name']);
        if ($rows->count() !== 1 || $rows->first()->name !== 'admin' || $rows->first()->guard_name !== 'sanctum') {
            $report['reason'] = 'legacy_admin_sanctum_identity_changed';
            return $report;
        }
        $assignment = DB::table('user_access_assignments')->where('user_id', $user->getKey())->first();
        $role = $assignment ? DB::table('access_roles')->where('id', $assignment->access_role_id)->first() : null;
        $level = $assignment ? DB::table('access_levels')->where('id', $assignment->access_level_id)->first() : null;
        if (!$role || !$level || $role->code !== 'ADMIN' || $level->code !== 'DEFAULT'
            || strtolower((string) $role->spatie_role_name) !== 'admin') {
            $report['reason'] = 'access_role_level_not_admin_default';
            return $report;
        }
        $portal = DB::table('access_portals')->where('code', 'human-resource')->where('is_active', true)->first();
        $dash = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'hr-dashboard')->where('is_active', true)->first() : null;
        $um = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'hr-user-management')->where('path', '/user-management')->where('is_active', true)->first() : null;
        if (!$portal || !$dash || !$um || (string) $um->permission_view !== 'user_management.view'
            || (string) $um->permission_update !== 'user_management.edit') {
            $report['reason'] = 'canonical_hr_um_catalog_mismatch';
            return $report;
        }
        $portalView = $this->matrixFlag('access_role_portal_permissions', 'portal_id', (string) $portal->id,
            (string) $role->id, (string) $level->id, 'can_view');
        $dashView = $this->matrixFlag('access_role_menu_permissions', 'menu_id', (string) $dash->id,
            (string) $role->id, (string) $level->id, 'can_view');
        $umView = $this->matrixFlag('access_role_menu_permissions', 'menu_id', (string) $um->id,
            (string) $role->id, (string) $level->id, 'can_view');
        $umEdit = $this->matrixFlag('access_role_menu_permissions', 'menu_id', (string) $um->id,
            (string) $role->id, (string) $level->id, 'can_edit');
        if (!$portalView || !$dashView || !$umView) {
            $report['reason'] = 'matrix_denied';
            return $report;
        }
        if (!$this->routeRequires('GET', 'api/v1/human-resource/dashboard', 'permission:auth.me')
            || !$this->routeRequires('GET', 'api/v1/user-management/overview', 'permission:user_management.view')) {
            $report['reason'] = 'route_permission_contract_changed';
            return $report;
        }
        $required = ['auth.me', 'user_management.view'];
        if ($umEdit) $required[] = 'user_management.edit';
        $rows = Permission::query()->where('guard_name', 'web')->whereIn('name', $required)->get(['id','name']);
        $permissions = $rows->pluck('id', 'name')->map(fn ($id) => (string) $id)->all();
        ksort($permissions); // stable fingerprint across DB query order
        if (count($permissions) !== count($required)) {
            $report['reason'] = 'permission_web_row_missing';
            return $report;
        }
        $currentIds = $user->permissions()->pluck('permissions.id')->map(fn ($v) => (string) $v)->all();
        $report['direct'] = array_values(array_filter($required, fn ($name) => in_array($permissions[$name], $currentIds, true)));
        $report['effective'] = array_values(array_filter($required, fn ($name) => $user->can($name)));
        $report['required'] = $required;
        $report['permissions'] = $permissions;
        $report['eligible'] = true;
        $report['reason'] = 'eligible';
        // Hash the exact scoped entitlement and guard role identity; no other matrix rows are changed.
        $report['scope_hash'] = hash('sha256', json_encode([
            (string)$user->getKey(), (string)$role->id, (string)$level->id, (string)$portal->id,
            (string)$dash->id, (string)$um->id, $portalView, $dashView, $umView, $umEdit,
            'admin:sanctum', $required, $permissions,
        ], JSON_UNESCAPED_SLASHES));
        $report['other_grants_hash'] = $this->otherGrantsHash($user);
        return $report;
    }

    /** @return string[] */
    public function protectedNames(User $user): array
    {
        if ((string) $user->getKey() !== self::USER_ID || !is_file($this->armFile())) return [];
        $report = $this->inspect($user);
        if (!$report['eligible']) return [];
        $arm = $this->loadArm();
        if (($arm['version'] ?? null) !== 'ERP-UM-V1-I04-HF05'
            || ($arm['user_id'] ?? null) !== self::USER_ID
            || ($arm['scope_hash'] ?? null) !== $report['scope_hash']) return [];
        return $report['required'];
    }

    /**
     * Only inserts web permission pivots absent from the active, exact matrix-approved
     * target. Should run inside the existing locked-user sync transaction.
     */
    public function restore(User $user, array $protectedNames): bool
    {
        if (!$protectedNames || array_diff($protectedNames, self::ALLOWED)) return false;
        if ((string) $user->getKey() !== self::USER_ID) return false;
        $report = $this->inspect($user);
        if (!$report['eligible'] || $report['required'] !== $protectedNames) return false;
        $arm = $this->loadArm();
        if (($arm['scope_hash'] ?? '') !== $report['scope_hash']) return false;
        $pivot = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $current = $user->permissions()->pluck('permissions.id')->map(fn ($id) => (string)$id)->all();
        $missing = array_filter($protectedNames, fn ($name) => !in_array($report['permissions'][$name], $current, true));
        if (!$missing) return false;
        $inserted = [];
        foreach ($missing as $name) {
            $id = (string) $report['permissions'][$name];
            $affected = (int) DB::table($pivot)->insertOrIgnore([[
                'model_type' => $user->getMorphClass(),
                'model_id' => (string) $user->getKey(),
                'permission_id' => $id,
            ]]);
            if ($affected > 0) $inserted[] = $id;
        }
        if ($inserted) $this->recordOwned($inserted);
        $user->unsetRelation('permissions');
        if ($inserted) app(PermissionRegistrar::class)->forgetCachedPermissions();
        return count($inserted) > 0;
    }

    /** @return array<string,mixed> */
    public function loadArm(): array
    {
        $path = $this->armFile();
        if (!is_file($path)) return [];
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    public function writeArm(array $data): void
    {
        $path = $this->armFile();
        if (is_file($path)) throw new \RuntimeException('HF05 already armed. Refusing to replace baseline.');
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create private HF05 journal directory.');
        }
        $handle = fopen($path, 'x');
        if ($handle === false) throw new \RuntimeException('Cannot create HF05 journal.');
        fwrite($handle, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        fclose($handle);
    }

    /** Record only direct web pivot IDs actually inserted by HF05 (not other patches). */
    private function recordOwned(array $ids): void
    {
        $arm = $this->loadArm();
        if (($arm['version'] ?? '') !== 'ERP-UM-V1-I04-HF05'
            || ($arm['user_id'] ?? '') !== self::USER_ID) {
            throw new \RuntimeException('HF05 arm journal lost before grant recording.');
        }
        $owned = array_values(array_unique(array_merge($arm['owned_permission_ids'] ?? [], $ids)));
        sort($owned);
        $arm['owned_permission_ids'] = $owned;
        $path = $this->armFile();
        $temp = $path.'.tmp.'.getmypid();
        if (file_put_contents($temp, json_encode($arm, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false
            || !rename($temp, $path)) {
            throw new \RuntimeException('HF05 could not atomically journal its own direct grants.');
        }
    }

    public function disarm(): void
    {
        $path = $this->armFile();
        if (is_file($path) && !unlink($path)) throw new \RuntimeException('Unable to remove HF05 arm file.');
    }

    public function otherGrantsHash(User $user): string
    {
        $pivot = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $ids = Permission::query()->where('guard_name', 'web')->whereIn('name', self::ALLOWED)
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
        $other = DB::table($pivot)->where('model_type', $user->getMorphClass())
            ->where('model_id', (string) $user->getKey())
            ->whereNotIn('permission_id', $ids)->orderBy('permission_id')->pluck('permission_id')->all();
        $roles = DB::table((string) config('permission.table_names.model_has_roles', 'model_has_roles'))
            ->where('model_type', $user->getMorphClass())->where('model_id', (string)$user->getKey())
            ->orderBy('role_id')->pluck('role_id')->all();
        return hash('sha256', json_encode([$other,$roles], JSON_UNESCAPED_SLASHES));
    }

    private function matrixFlag(string $table, string $entityKey, string $entityId,
        string $roleId, string $levelId, string $column): bool
    {
        $q = DB::table($table)->where('access_role_id', $roleId)->where($entityKey, $entityId);
        $exact = (clone $q)->where('access_level_id', $levelId)->get();
        $base = (clone $q)->whereNull('access_level_id')->get();
        if ($exact->count() > 1 || $base->count() > 1) return false;
        $row = $exact->first() ?: $base->first();
        return (bool) ($row->{$column} ?? false);
    }

    private function routeRequires(string $method, string $uri, string $exactPermissionMiddleware): bool
    {
        $hits = 0;
        foreach (Route::getRoutes() as $route) {
            if (trim((string)$route->uri(), '/') !== $uri || !in_array($method, $route->methods(), true)) continue;
            $middleware = array_map('strval', $route->gatherMiddleware());
            if (!in_array('auth:sanctum', $middleware, true) || !in_array($exactPermissionMiddleware, $middleware, true)) return false;
            $hits++;
        }
        return $hits === 1;
    }
}
