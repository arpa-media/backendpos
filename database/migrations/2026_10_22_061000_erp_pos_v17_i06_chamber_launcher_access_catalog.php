<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * V17-I06 additive Access Matrix catalogue; no role grants or data migrations.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException("V17-I06 requires {$table}; install previous iterations.");
        }
        if (! DB::table('access_menus')->where('code', 'v17-tkj-chambers')->exists()) {
            throw new RuntimeException('V17-I06 requires I05 Chamber navigator catalogue.');
        }
        $now = now();
        $navigationId = DB::table('access_portals')->where('code', 'v17-navigation')->value('id');
        if (! $navigationId) {
            $navigationId = (string) Str::ulid();
            DB::table('access_portals')->insert([
                'id' => $navigationId, 'code' => 'v17-navigation', 'name' => 'Navigasi Chamber TKJ',
                'description' => 'Katalog antarmuka navigasi (bukan izin data ERP).',
                'sort_order' => 980, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $brandId = DB::table('access_portals')->where('code', 'v17-brand')->value('id');
        if (! $brandId) {
            $brandId = (string) Str::ulid();
            DB::table('access_portals')->insert([
                'id' => $brandId, 'code' => 'v17-brand', 'name' => 'Brand TKJ',
                'description' => 'V17 Chamber Brand, independent of APB Warehouse.',
                'sort_order' => 981, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        foreach (['v17.chamber_portals.view', 'v17.brand_portal.view'] as $permission) {
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert([
                    'name' => $permission, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        foreach ([
            ['v17-chamber-portals', $navigationId, 'Portal dalam Chamber TKJ', '/backoffice/chambers/:chamberCode', 'v17.chamber_portals.view', 983],
            ['v17-brand-portal', $brandId, 'Portal Brand TKJ', '/backoffice/brand', 'v17.brand_portal.view', 984],
        ] as [$code, $portalId, $name, $path, $permission, $sort]) {
            if (DB::table('access_menus')->where('code', $code)->exists()) continue;
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => $portalId,
                'code' => $code, 'name' => $name, 'path' => $path,
                'sort_order' => $sort, 'permission_view' => $permission,
                'permission_create' => null, 'permission_update' => null,
                'permission_delete' => null, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
    public function down(): void
    {
        // No destructive down: shared Access Matrix rows may have audit/role references.
    }
};
