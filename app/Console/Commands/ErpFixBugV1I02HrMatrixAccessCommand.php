<?php

declare(strict_types=1);
namespace App\Console\Commands;

use App\Models\{AccessRole, AccessLevel, AccessPortal, AccessMenu, AccessRoleMenuPermission, AccessRolePortalPermission, User, UserAccessAssignment};
use App\Services\UserManagementService;
use App\Support\ErpFixBugV1I02MatrixAccess as Policy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use RuntimeException;
use Throwable;

/** Explicit, narrowly scoped policy setup. No login-side writes, no seeder. */
final class ErpFixBugV1I02HrMatrixAccessCommand extends Command
{
    protected $signature = 'erp:fix-bug:i02-hr-matrix-access {--apply : Apply HR base and active-level policy}';
    protected $description = 'Audit or enable dedicated Access Matrix edit for all active HR levels';

    public function handle(UserManagementService $management): int
    {
        try {
            $apply = (bool) $this->option('apply');
            if (config('permission.teams', false) || !array_key_exists('web', (array) config('auth.guards', []))) {
                throw new RuntimeException('Requires web guard and Spatie teams disabled.');
            }
            $result = $apply ? DB::transaction(fn () => $this->runPolicy($management, true)) : $this->runPolicy($management, false);
            if ($apply) app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('I02 SAFE_STOP: '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function runPolicy(UserManagementService $management, bool $apply): array
    {
        $roleQuery = AccessRole::query()->where('code', 'HR');
        $roles = ($apply ? $roleQuery->lockForUpdate() : $roleQuery)->get();
        if ($roles->count() !== 1 || !$roles->first()->is_active) throw new RuntimeException('Expected exactly one active HR Access Role.');
        $role = $roles->first()->load('userType');
        if (strtoupper((string) $role->userType?->code) !== 'BACKOFFICE') throw new RuntimeException('HR must be BACKOFFICE.');
        $portal = AccessPortal::query()->where('code', 'human-resource')->where('is_active', true)->sole();
        $um = AccessMenu::query()->where('code', 'hr-user-management')->where('is_active', true)->sole();
        if ((string) $um->portal_id !== (string) $portal->id || $um->permission_view !== 'user_management.view' || $um->permission_update !== 'user_management.edit') throw new RuntimeException('Existing HR User Management catalog differs.');
        $matches = AccessMenu::query()->where('code', Policy::CODE)->orWhere('path', Policy::PATH)
            ->orWhere('permission_update', Policy::PERMISSION)->orWhere('permission_view', Policy::PERMISSION)
            ->orWhere('permission_create', Policy::PERMISSION)->orWhere('permission_delete', Policy::PERMISSION)->get();
        if ($matches->count() > 1) throw new RuntimeException('Duplicate I02 policy catalog.');
        $menu = $matches->first();
        if ($menu && ($menu->code !== Policy::CODE || $menu->path !== Policy::PATH || $menu->permission_update !== Policy::PERMISSION
            || $menu->permission_view || $menu->permission_create || $menu->permission_delete || !$menu->is_active || (string) $menu->portal_id !== (string) $portal->id)) throw new RuntimeException('I02 policy catalog conflict.');
        $levels = AccessLevel::query()->where('is_active', true)->orderBy('id')->get();
        $scopes = array_merge([null], $levels->all());
        $assignments = UserAccessAssignment::query()->where('access_role_id', $role->id)->orderBy('user_id')->get();
        $users = []; $levelIds = $levels->pluck('id')->map('strval')->all();
        foreach ($assignments as $a) {
            if ($a->access_level_id !== null && !in_array((string) $a->access_level_id, $levelIds, true)) continue;
            $uid = (string) $a->user_id;
            if (isset($users[$uid])) throw new RuntimeException('Duplicate HR assignment.');
            $q = User::query()->whereKey($uid);
            $user = ($apply ? $q->lockForUpdate() : $q)->firstOrFail();
            $aq = UserAccessAssignment::query()->where('user_id', $uid);
            $actual = ($apply ? $aq->lockForUpdate() : $aq)->get();
            if ($actual->count() !== 1 || (string) $actual->first()->access_role_id !== (string) $role->id || (string) $actual->first()->access_level_id !== (string) $a->access_level_id) throw new RuntimeException('Assignment changed; retry during maintenance.');
            $users[$uid] = $user;
        }
        $before = []; $scopeSummary = [];
        foreach ($scopes as $level) {
            $key = (string) ($level?->id ?? '');
            $a = new UserAccessAssignment(['access_role_id'=>$role->id,'access_level_id'=>$level?->id]);
            // Explicit properties avoid assumptions about fillable keys.
            $a->access_role_id = $role->id; $a->access_level_id = $level?->id;
            $a->setRelation('role', $role); $a->setRelation('level', $level);
            $snapshot = $management->buildSessionAccess(new User(), $a, true);
            $before[$key] = [$a, $snapshot];
            $scopeSummary[] = ['level'=>$level?->code ?? 'BASE/ALL', 'already_matrix_edit'=>Policy::canEdit($snapshot['menus'])];
        }
        $drift = $this->drift($management, $users);
        $report = ['contract'=>'ERP-FIX-BUG-V1-I02-HR-MATRIX-ACCESS', 'mode'=>$apply?'APPLY':'READ_ONLY', 'role'=>'HR', 'scopes'=>$scopeSummary,
            'assigned_users'=>count($users), 'excluded_inactive_level_assignments'=>$assignments->count()-count($users), 'existing_matrix_spatie_drift_users'=>$drift,
            'i01_runtime_uat'=>'PENDING_OR_SEPARATE', 'database_writes'=>0];
        if (!$apply) return $report + ['status'=>'REVIEW_BEFORE_APPLY', 'note'=>'Apply validates no unrelated effective menu changes; any conflict rolls back.'];
        // Explicit catalog creation, not a navigable route. Existing I10 policy-only
        // validation restricts this row to Edit and denies View/Create/Delete.
        $menu ??= AccessMenu::query()->create(['portal_id'=>$portal->id,'code'=>Policy::CODE,'name'=>'Access Matrix · Edit (Delegasi)',
            'path'=>Policy::PATH,'sort_order'=>21,'permission_update'=>Policy::PERMISSION,'is_active'=>true]);
        $permissions = [Permission::findOrCreate('user_management.view', 'web'), Permission::findOrCreate(Policy::PERMISSION, 'web')];
        if ($permissions[1]->roles()->exists()) throw new RuntimeException('Dedicated Matrix permission must not be inherited via a Spatie role; review I01.');
        // Base supports future levels; existing exact overrides must also be updated.
        // Only existing override rows are written for non-base scopes to preserve inheritance.
        foreach ($scopes as $level) {
            $keys = ['access_role_id'=>$role->id, 'access_level_id'=>$level?->id];
            $this->grantRow(AccessRolePortalPermission::class, $keys+['portal_id'=>$portal->id], ['can_view'=>true], $level === null);
            $this->grantRow(AccessRoleMenuPermission::class, $keys+['menu_id'=>$um->id], ['can_view'=>true], $level === null);
            $this->grantRow(AccessRoleMenuPermission::class, $keys+['menu_id'=>$menu->id], ['can_view'=>false,'can_create'=>false,'can_edit'=>true,'can_delete'=>false], $level === null);
        }
        foreach ($before as [$a, $snapshot]) {
            $after = $management->buildSessionAccess(new User(), $a, true);
            if (!Policy::canEdit($after['menus'])) throw new RuntimeException('HR effective Matrix grant missing.');
            if ($this->otherFlags($snapshot) !== $this->otherFlags($after)) throw new RuntimeException('Enabling HR portal would activate unrelated menu/approval rights; review Matrix before applying.');
        }
        // Only two named web permissions are added; do not rewrite roles or unrelated
        // direct grants. I01 independently handles inherited legacy conflicts.
        $added = 0;
        foreach ($users as $user) {
            $desired = $management->matrixPermissionNamesForUser($user);
            foreach ($permissions as $permission) {
                if (!in_array($permission->name, $desired, true)) throw new RuntimeException('Normalized Matrix does not authorize required permission.');
                if (!$user->permissions()->where('name', $permission->name)->where('guard_name','web')->exists()) {
                    $user->givePermissionTo($permission); $added++;
                }
            }
        }
        $report['database_writes'] = 'SCOPED_POLICY_AND_DIRECT_GRANTS_ONLY';
        $report['direct_grants_added'] = $added;
        $report['verified_scopes'] = count($before);
        $report['remaining_matrix_spatie_drift_users'] = $this->drift($management, $users);
        return $report + ['status'=>'APPLIED_SCOPED_HR_POLICY_RUNTIME_UAT_PENDING'];
    }

    private function grantRow(string $model, array $keys, array $flags, bool $create): void
    {
        $rows = $model::query()->where($keys)->lockForUpdate()->get();
        if ($rows->count() > 1) throw new RuntimeException('Duplicate Matrix scope row.');
        $row = $rows->first();
        if (!$row && $create) $row = new $model($keys);
        if ($row) { $row->fill($flags); if (!$row->exists || $row->isDirty()) $row->save(); }
    }

    private function otherFlags(array $snapshot): array
    {
        $result = [];
        foreach ($snapshot['menus'] as $m) {
            if ($m['code'] === Policy::CODE) continue;
            $result[$m['id']] = [$m['code'] === 'hr-user-management' ? false : (bool) $m['can_view'], (bool) $m['can_create'], (bool) $m['can_edit'], (bool) $m['can_delete']];
        }
        ksort($result);
        return $result;
    }

    private function drift(UserManagementService $management, array $users): int
    {
        $count = 0;
        $owned = AccessMenu::query()->get(['permission_view','permission_create','permission_update','permission_delete'])
            ->flatMap(fn ($m) => array_values($m->getAttributes()))->filter()->unique()->all();
        foreach ($users as $user) {
            $desired = $management->matrixPermissionNamesForUser($user);
            $actual = $user->fresh()->getAllPermissions()->where('guard_name', 'web')->pluck('name')->all();
            // Also flag stale extra Matrix-owned grants; unrelated foreign grants ignored.
            if (array_diff($desired, $actual) || array_diff(array_intersect($actual, $owned), $desired)) $count++;
        }
        return $count;
    }
}
