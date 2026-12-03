<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserManagementService;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Explicit grant bootstrap for ADMIN / DEFAULT ONLY. No blanket role grant. */
final class ErpV11I02AdminAccessCommand extends Command
{
    protected $signature = 'erp-v11:i02-admin-access
        {--apply : Create missing exact-level Matrix rows and permissions}
        {--sync-users : With --apply, reconcile currently assigned ADMIN/DEFAULT users}';
    protected $description = 'ERP V11 I02: audit/provision explicit ADMIN DEFAULT PRv2 review and read-only Finance grants';

    public function handle(): int
    {
        if ($this->option('sync-users') && !$this->option('apply')) {
            $this->error('Use --sync-users together with --apply.'); return self::FAILURE;
        }
        try {
            $plan = $this->prepare();
            $this->info('ADMIN/DEFAULT grant plan (' . count($plan['menus']) . ' menus; portal + exact level only)');
            foreach ($plan['menus'] as $menu) {
                $this->line($menu['code'] . ': View=' . ($menu['view'] ? '1' : '0')
                    . ' Edit=' . ($menu['edit'] ? '1' : '0') . ' status=' . $menu['status']);
            }
            $this->line('Portal status=' . $plan['portal_status']);
            if (!$this->option('apply')) { $this->info('DRY-RUN: no DB writes.'); return self::SUCCESS; }
            DB::transaction(function () use ($plan): void {
                $now = now();
                if ($plan['portal_status'] === 'MISSING') {
                    DB::table('access_role_portal_permissions')->insert([
                        'id' => (string) Str::ulid(), 'access_role_id' => $plan['role'],
                        'access_level_id' => $plan['level'], 'portal_id' => $plan['portal'],
                        'can_view' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                foreach ($plan['menus'] as $entry) {
                    if ($entry['status'] === 'MISSING') {
                        DB::table('access_role_menu_permissions')->insert([
                            'id' => (string) Str::ulid(), 'access_role_id' => $plan['role'],
                            'access_level_id' => $plan['level'], 'menu_id' => $entry['id'],
                            'can_view' => $entry['view'], 'can_create' => false,
                            'can_edit' => $entry['edit'], 'can_delete' => false,
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                    }
                    foreach ($entry['permissions'] as $name) {
                        Permission::findOrCreate($name, 'web');
                    }
                }
            }, 3);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->info('APPLY PASS: exact ADMIN/DEFAULT grants created where missing; existing grants preserved.');
            if ($this->option('sync-users')) {
                $userIds = DB::table('user_access_assignments')
                    ->where('access_role_id', $plan['role'])->where('access_level_id', $plan['level'])
                    ->pluck('user_id')->unique();
                foreach ($userIds as $id) {
                    $user = User::query()->find($id);
                    if ($user && $user->is_active) {
                        app(UserManagementService::class)->syncUserPermissions($user);
                        $this->line('SYNC ' . (string) $id);
                    }
                }
                $this->info('SYNC complete. Re-login/refresh Backoffice for a fresh access snapshot.');
            }
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('FAIL CLOSED: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    private function prepare(): array
    {
        foreach (['access_roles', 'access_levels', 'access_portals', 'access_menus',
            'access_role_portal_permissions', 'access_role_menu_permissions',
            'user_access_assignments', 'permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('Missing table: ' . $table);
        }
        $role = DB::table('access_roles')->where('code', 'ADMIN')->where('is_active', true)->limit(2)->get(['id']);
        $level = DB::table('access_levels')->where('code', 'DEFAULT')->where('is_active', true)->limit(2)->get(['id']);
        $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
            ->where('is_active', true)->limit(2)->get(['id']);
        if ($role->count() !== 1 || $level->count() !== 1 || $portal->count() !== 1) {
            throw new RuntimeException('Need exactly one active ADMIN role, DEFAULT level and PRv2 portal. Run existing catalog migrations first.');
        }
        $roleId = (string)$role->first()->id;
        $levelId = (string)$level->first()->id;
        $portalId = (string)$portal->first()->id;
        $portalStatus = $this->grantState('access_role_portal_permissions', 'portal_id', $portalId,
            $roleId, $levelId, ['can_view' => true]);
        $menus = [];
        foreach (Catalog::chamberEntitlements() as $entry) {
            $menus[] = [$entry['approval_menu'], $entry['approval_view'], $entry['approval_process'], true];
        }
        // Finance stage access is READ-ONLY, not Finance PROCESS permission.
        $menus[] = ['pur-v2-approval-finance-reviewer', 'purchasing_v2.approval.finance_reviewer.view',
            'purchasing_v2.approval.finance_reviewer.process', false];
        $menus[] = ['pur-v2-approval-finance-approver', 'purchasing_v2.approval.finance_approver.view',
            'purchasing_v2.approval.finance_approver.process', false];
        $result = [];
        foreach ($menus as [$code, $view, $process, $allowEdit]) {
            $rows = DB::table('access_menus')->where('portal_id', $portalId)
                ->where('code', $code)->where('is_active', true)->limit(2)
                ->get(['id', 'permission_view', 'permission_update']);
            if ($rows->count() !== 1 || (string)$rows->first()->permission_view !== $view
                || (string)$rows->first()->permission_update !== $process) {
                throw new RuntimeException('Invalid/missing active menu or permission mapping: ' . $code);
            }
            $menuId = (string)$rows->first()->id;
            $status = $this->grantState('access_role_menu_permissions', 'menu_id', $menuId,
                $roleId, $levelId, $allowEdit ? ['can_view' => true, 'can_edit' => true] : ['can_view' => true]);
            $result[] = ['code' => $code, 'id' => $menuId, 'view' => true, 'edit' => $allowEdit,
                'status' => $status, 'permissions' => $allowEdit ? [$view, $process] : [$view]];
        }
        return ['role' => $roleId, 'level' => $levelId, 'portal' => $portalId,
            'portal_status' => $portalStatus, 'menus' => $result];
    }

    private function grantState(string $table, string $column, string $resource,
        string $role, string $level, array $mustBe): string
    {
        $rows = DB::table($table)->where('access_role_id', $role)
            ->where('access_level_id', $level)->where($column, $resource)->limit(2)->get();
        if ($rows->count() > 1) throw new RuntimeException('Duplicate level grant: ' . $table . '/' . $resource);
        if (!$rows->count()) return 'MISSING';
        $row = $rows->first();
        foreach ($mustBe as $field => $enabled) {
            if ((bool) $row->{$field} !== $enabled) {
                throw new RuntimeException('Explicit existing ADMIN/DEFAULT DENY must be managed in User Management: '
                    . $table . '/' . $resource . '/' . $field);
            }
        }
        return 'EXISTS';
    }
}
