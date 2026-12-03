<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Additive access catalog only: no default grants, journal or stock mutations. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions',
            'access_role_portal_permissions', 'access_role_menu_permissions',
            'stk_par_stocks', 'stk_stock_opnames', 'cogs_sale_consumptions',
            'cogs_v10_i08_spoil_evidences'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I13 prerequisite missing: '.$table);
        }
        DB::transaction(static function (): void {
            $portal = DB::table('access_portals')->where('code', 'hpp')->where('is_active', true)->first();
            if (!$portal) throw new RuntimeException('I13 requires Finance HPP portal from I01.');
            $permission = 'v10.hpp.stock_valuation.view'; $now = now();
            if (!DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert(['name' => $permission, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now]);
            }
            $code = 'erp-v10-hpp-stock-valuation'; $path = '/portal/hpp/stock-valuation';
            $menu = DB::table('access_menus')->where('code', $code)->first();
            if ($menu && ((string) $menu->portal_id !== (string) $portal->id ||
                (string) $menu->path !== $path || (string) $menu->permission_view !== $permission ||
                !(bool) $menu->is_active)) throw new RuntimeException('I13 Access Matrix collision (no overwrite).');
            if (!$menu) {
                if (DB::table('access_menus')->where('path', $path)->exists()) {
                    throw new RuntimeException('I13 route path belongs to another menu.');
                }
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(), 'portal_id' => (string) $portal->id,
                    'code' => $code, 'name' => 'Valuasi Stock', 'path' => $path,
                    'sort_order' => 30, 'permission_view' => $permission,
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
        // Preserve menu, role grants and permission history; code rollback is checksummed.
    }
};
