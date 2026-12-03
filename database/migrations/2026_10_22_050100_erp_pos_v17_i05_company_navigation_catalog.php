<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    /**
     * Register I05's navigation screens in the existing Access Matrix catalogue.
     * They remain navigation-only: this migration never grants Spatie permissions,
     * updates legacy assignment, or authorizes BKJB/MDMF/APB data.
     */
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException("V17-I05 requires table {$table}; install I01-I04 first.");
            }
        }
        $portalId = DB::table('access_portals')->where('code', 'sales')->value('id');
        if (!$portalId) {
            throw new RuntimeException('V17-I05: legacy sales/backoffice Access Matrix portal is missing.');
        }
        $now = now();
        foreach (['v17.company_picker.view', 'v17.chamber_launcher.view'] as $permission) {
            if (!DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert([
                    'name' => $permission, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        foreach ([
            ['v17-company-picker', 'Pilih PT / Unit Bisnis', '/backoffice/company', 'v17.company_picker.view', 981],
            ['v17-tkj-chambers', 'Chamber TKJ (Navigator)', '/backoffice/chambers', 'v17.chamber_launcher.view', 982],
        ] as [$code, $name, $path, $view, $sort]) {
            if (DB::table('access_menus')->where('code', $code)->exists()) continue;
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => $portalId, 'code' => $code,
                'name' => $name, 'path' => $path, 'sort_order' => $sort,
                'permission_view' => $view, 'permission_create' => null,
                'permission_update' => null, 'permission_delete' => null,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // No destructive down migration for shared Access Matrix catalogues.
    }
};
