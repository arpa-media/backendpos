<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** V20-I01: additive catalogue, no role/user grants and no business writes. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("V20-I01 requires Access Matrix table: {$table}");
            }
        }

        $now = now();
        $portalCode = 'outlet-shopping';
        $menuCode = 'v20-outlet-shopping-dashboard';
        $path = '/portal/outlet-shopping/dashboard';
        $permission = 'outlet_shopping.portal.view';

        $portalId = DB::table('access_portals')->where('code', $portalCode)->value('id');
        if (! $portalId) {
            $portalId = (string) Str::ulid();
            DB::table('access_portals')->insert([
                'id' => $portalId, 'code' => $portalCode,
                'name' => 'Outlet Shopping',
                'description' => 'FnB Purchasing & Procurement: Outlet Shopping (V20).',
                'sort_order' => 275, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        if (! DB::table('permissions')->where('name', $permission)
            ->where('guard_name', 'web')->exists()) {
            DB::table('permissions')->insert([
                'name' => $permission, 'guard_name' => 'web',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $existing = DB::table('access_menus')->where('code', $menuCode)->first();
        if ($existing) {
            if ((string) $existing->portal_id !== (string) $portalId
                || (string) $existing->path !== $path) {
                throw new RuntimeException('V20-I01 menu code conflicts with existing Access Matrix row.');
            }
        } else {
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => $portalId,
                'code' => $menuCode, 'name' => 'Outlet Shopping',
                'path' => $path, 'sort_order' => 10,
                'permission_view' => $permission,
                'permission_create' => null, 'permission_update' => null,
                'permission_delete' => null, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // Name-only edit: keep chamber code, role names, and assignments.
        if (Schema::hasTable('v17_chambers')) {
            DB::table('v17_chambers')
                ->whereIn('code', ['PURCHASING', 'purchasing-procurement'])
                ->where('name', 'Purchasing & Procurement')
                ->update(['name' => 'FnB Purchasing & Procurement', 'updated_at' => $now]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Shared Access Matrix rows may acquire grants after installation.
        // No destructive rollback of catalogue, audit, or role assignments.
    }
};
