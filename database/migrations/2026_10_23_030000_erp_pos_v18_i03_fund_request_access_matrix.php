<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        // Existing menu is canonical; do not create a shadow menu or broad grant.
        if (Schema::hasTable('access_roles') && Schema::hasTable('access_menus')
            && Schema::hasTable('access_role_menu_permissions')) {
            $roleIds = DB::table('access_roles')->whereIn('code', [
                'SQUAD', 'SQUAD_DEFAULT', 'CASHIER', 'BARISTA', 'KITCHEN',
                'squad', 'squad_default', 'cashier', 'barista', 'kitchen',
            ])->pluck('id');
            $menuIds = DB::table('access_menus')
                ->whereIn('code', ['purchasing-fund-requests', 'report-fund-requests'])
                ->pluck('id');
            if ($roleIds->isNotEmpty() && $menuIds->isNotEmpty()) {
                DB::table('access_role_menu_permissions')
                    ->whereIn('access_role_id', $roleIds)
                    ->whereIn('menu_id', $menuIds)
                    ->update([
                        'can_view' => false, 'can_create' => false,
                        'can_edit' => false, 'can_delete' => false,
                        'updated_at' => now(),
                    ]);
            }
        }

        // Revoke role-derived grants only for POS/Squad roles. This does not
        // delete permission definitions, user-specific grants, or other menus.
        if (Schema::hasTable('roles') && Schema::hasTable('permissions')
            && Schema::hasTable('role_has_permissions')) {
            $roleIds = DB::table('roles')->whereIn(DB::raw('LOWER(name)'), [
                'squad', 'squad_default', 'cashier', 'barista', 'kitchen',
            ])->pluck('id');
            $permissionIds = DB::table('permissions')
                ->where('name', 'like', 'purchasing.fund_request.%')->pluck('id');
            if ($roleIds->isNotEmpty() && $permissionIds->isNotEmpty()) {
                DB::table('role_has_permissions')->whereIn('role_id', $roleIds)
                    ->whereIn('permission_id', $permissionIds)->delete();
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    // Security revocations are intentionally not silently re-granted on rollback.
    public function down(): void {}
};
