<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserManagementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * ERP-PERMISSION-V1-I03 — READ ONLY. Inspect exact guard identity and effective
 * Matrix snapshot for a selected identity. Never provisions, syncs or repairs.
 * Do not log the output publicly; it describes authorization policy.
 */
final class ErpPermissionV1I03InspectCommand extends Command
{
    protected $signature = 'erp-permission:i03-inspect {--nisj= : Existing NISJ of the target account}';

    protected $description = 'Read-only guard and Access Matrix inspection for ERP Permission V1 I03';

    public function handle(UserManagementService $userManagement): int
    {
        $nisj = trim((string) $this->option('nisj'));
        if ($nisj === '' || strlen($nisj) > 64) {
            $this->error('Provide --nisj with an existing NISJ (max 64 characters).');
            return self::FAILURE;
        }

        $user = User::query()->where('nisj', $nisj)->first();
        if (! $user) {
            $this->error('User not found. No records were changed.');
            return self::FAILURE;
        }

        $modelType = $user->getMorphClass();
        $uid = (string) $user->getKey();
        $rolePivot = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $permissionPivot = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');

        $roles = DB::table($rolePivot)
            ->join('roles', 'roles.id', '=', $rolePivot.'.role_id')
            ->where($rolePivot.'.model_type', $modelType)
            ->where($rolePivot.'.model_id', $uid)
            ->orderBy('roles.guard_name')->orderBy('roles.name')
            ->get(['roles.id', 'roles.name', 'roles.guard_name']);

        $direct = DB::table($permissionPivot)
            ->join('permissions', 'permissions.id', '=', $permissionPivot.'.permission_id')
            ->where($permissionPivot.'.model_type', $modelType)
            ->where($permissionPivot.'.model_id', $uid)
            ->orderBy('permissions.guard_name')->orderBy('permissions.name')
            ->get(['permissions.id', 'permissions.name', 'permissions.guard_name']);

        $roleIds = $roles->pluck('id')->all();
        $inherited = $roleIds === [] ? collect() : DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->whereIn('role_has_permissions.role_id', $roleIds)
            ->orderBy('permissions.guard_name')->orderBy('permissions.name')
            ->distinct()
            ->get(['permissions.name', 'permissions.guard_name']);

        // Passing readOnly=true is critical: no assignment creation and no
        // ConsoleCanonicalAccessRecoveryService::ensureReady() side effects.
        $access = $userManagement->buildSessionAccess($user, null, true);
        $selected = collect($access['menus'] ?? [])
            ->filter(static fn (array $menu): bool => in_array((string) ($menu['code'] ?? ''), [
                'hr-dashboard', 'hr-user-management',
            ], true) || (string) ($menu['path'] ?? '') === '/user-management')
            ->map(static fn (array $menu): array => [
                'code' => $menu['code'] ?? null,
                'can_view' => (bool) ($menu['can_view'] ?? false),
                'can_edit' => (bool) ($menu['can_edit'] ?? false),
                'permission_view' => $menu['permission_view'] ?? null,
                'permission_update' => $menu['permission_update'] ?? null,
            ])->values()->all();

        $output = [
            'audit' => 'ERP-PERMISSION-V1-I03-READ-ONLY',
            'default_permission_guard' => (string) config('auth.defaults.guard', 'web'),
            'teams_enabled' => (bool) config('permission.teams', false),
            'user_id' => $uid,
            'access_role' => data_get($access, 'role.code'),
            'access_level' => data_get($access, 'level.code'),
            'roles' => $roles->map(static fn ($row): array => [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'guard' => (string) $row->guard_name,
            ])->values()->all(),
            'direct_permissions' => $direct->map(static fn ($row): array => [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'guard' => (string) $row->guard_name,
            ])->values()->all(),
            'inherited_permissions' => $inherited->map(static fn ($row): array => [
                'name' => (string) $row->name,
                'guard' => (string) $row->guard_name,
            ])->values()->all(),
            'hr_um_matrix' => $selected,
            'warning' => 'Diagnostic only; this command does not fix missing grants or normalize guards.',
        ];

        $this->line(json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}
