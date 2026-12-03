<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * ERP V10 I01: expand-only independent COGS/HPP portals.
 * No grants are inserted into access_role_portal_permissions / menu permissions,
 * role_has_permissions, model_has_permissions or model_has_roles.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("ERP V10 I01: missing {$table}; install baseline Access Matrix first.");
            }
        }

        DB::transaction(static function (): void {
            $now = now();
            foreach ([
                ['cogs', 'COGS', 'COGS Operasional; independent of legacy warehouse portal.', 520, 'v10.cogs.portal.view', 'erp-v10-cogs-dashboard', '/portal/cogs/dashboard'],
                ['hpp', 'HPP', 'HPP Finance; independent of legacy warehouse portal.', 521, 'v10.hpp.portal.view', 'erp-v10-hpp-dashboard', '/portal/hpp/dashboard'],
            ] as [$code, $name, $description, $sort, $permission, $menuCode, $path]) {
                $portal = DB::table('access_portals')->where('code', $code)->first();
                if ($portal && (string) $portal->name !== $name) {
                    throw new RuntimeException("ERP V10 I01: portal code {$code} already belongs to '{$portal->name}'. Aborted.");
                }
                if (! $portal) {
                    $portalId = (string) Str::ulid();
                    DB::table('access_portals')->insert([
                        'id' => $portalId, 'code' => $code, 'name' => $name,
                        'description' => $description, 'sort_order' => $sort,
                        'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                } else {
                    $portalId = (string) $portal->id;
                    if (! $portal->is_active) {
                        throw new RuntimeException("ERP V10 I01: existing portal {$code} is inactive; review it manually.");
                    }
                }

                if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert([
                        'name' => $permission, 'guard_name' => 'web',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }

                $menu = DB::table('access_menus')->where('code', $menuCode)->first();
                if ($menu && ((string) $menu->portal_id !== $portalId
                        || (string) $menu->path !== $path
                        || (string) $menu->permission_view !== $permission)) {
                    throw new RuntimeException("ERP V10 I01: menu collision {$menuCode}; aborted.");
                }
                if (! $menu) {
                    // Dashboard only. Business actions are registered in their respective V10 iterations.
                    DB::table('access_menus')->insert([
                        'id' => (string) Str::ulid(), 'portal_id' => $portalId,
                        'code' => $menuCode, 'name' => 'Dashboard', 'path' => $path,
                        'sort_order' => 10, 'permission_view' => $permission,
                        'permission_create' => null, 'permission_update' => null,
                        'permission_delete' => null, 'is_active' => true,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }, 3);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Intentional: preserve production Matrix assignments and history.
        // The guarded code rollback disables these portals without destructive DB changes.
    }
};
