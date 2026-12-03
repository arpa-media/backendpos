<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Catalog entry only. Does not grant roles, rewrite historical recipes, or add transaction tables. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions', 'access_role_portal_permissions',
            'access_role_menu_permissions', 'stk_par_stocks', 'stk_stock_opnames',
            'cogs_v10_i08_spoil_evidences', 'cogs_sale_consumptions'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException('I10 prerequisite missing: '.$table);
        }
        DB::transaction(static function (): void {
            $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
            if (! $portal) throw new RuntimeException('I10 needs COGS portal I01.');
            $now = now(); $permission = 'v10.cogs.value_cogs.view';
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert(['name' => $permission, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now]);
            }
            $code = 'erp-v10-cogs-value-cogs'; $path = '/portal/cogs/value-cogs';
            $menu = DB::table('access_menus')->where('code', $code)->first();
            if ($menu && ((string) $menu->portal_id !== (string) $portal->id
                || (string) $menu->path !== $path || (string) $menu->permission_view !== $permission
                || ! (bool) $menu->is_active)) {
                throw new RuntimeException('I10 Access Matrix menu collision, no overwrite.');
            }
            if (! $menu) {
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(), 'portal_id' => (string) $portal->id,
                    'code' => $code, 'name' => 'Value COGS', 'path' => $path,
                    'sort_order' => 70, 'permission_view' => $permission,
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
        // Intentionally leave Access Matrix and grants for guarded code rollback.
    }
};
