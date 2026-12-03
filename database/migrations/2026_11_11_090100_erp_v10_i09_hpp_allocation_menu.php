<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Only Access Matrix catalogue/Spatie metadata, NO auto grants, NO HPP posting. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions', 'access_role_menu_permissions',
            'access_role_portal_permissions', 'cogs_sale_consumptions', 'cogs_sale_consumption_items',
            'cogs_v10_i08_spoil_evidences', 'stk_stock_opnames'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException('I09 prerequisite missing: '.$table);
        }
        DB::transaction(static function (): void {
            $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
            if (! $portal) throw new RuntimeException('I09 requires ERP V10 COGS portal.');
            $now = now(); $permission = 'v10.cogs.hpp_allocation.view';
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert(['name' => $permission, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now]);
            }
            $code = 'erp-v10-cogs-hpp-allocation';
            $path = '/portal/cogs/hpp-allocation';
            $menu = DB::table('access_menus')->where('code', $code)->first();
            if ($menu && ((string) $menu->portal_id !== (string) $portal->id
                || (string) $menu->path !== $path || (string) $menu->permission_view !== $permission
                || ! (bool) $menu->is_active)) {
                throw new RuntimeException('I09 HPP Allocation menu collision.');
            }
            if (! $menu) {
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(), 'portal_id' => (string) $portal->id,
                    'code' => $code, 'name' => 'Variance → HPP Allocation', 'path' => $path,
                    'sort_order' => 60, 'permission_view' => $permission,
                    'permission_create' => null, 'permission_update' => null,
                    'permission_delete' => null, 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Never destroy menu rights configured after deployment on code rollback.
    }
};
