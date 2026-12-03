<?php

declare(strict_types=1);

use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Expand-only catalog: no user, access-role, Spatie-role or level grants.
 * Access Matrix operators must explicitly enable portal+menus for each role/level.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions', 'access_levels',
            'access_role_portal_permissions', 'access_role_menu_permissions',
            'v17_user_company_memberships', 'v17_user_company_chambers',
            'v17_company_chamber_executives'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException("Purchasing V2 I03 prerequisite missing: {$table}");
            }
        }

        DB::transaction(static function (): void {
            $now = now();
            $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)->first();
            $portalId = (string) ($portal?->id ?? Str::ulid());
            if (!$portal) {
                DB::table('access_portals')->insert([
                    'id' => $portalId,
                    'code' => Catalog::PORTAL_CODE,
                    'name' => 'Pengajuan Dana V2 · Access Matrix',
                    'description' => 'Per-chamber request and approval permissions. No automatic grants. I04 adds entry cards.',
                    'sort_order' => 986,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            foreach (['REVIEWER' => 'Finance Reviewer', 'APPROVER' => 'Finance Approver'] as $code => $name) {
                if (!DB::table('access_levels')->where('code', $code)->exists()) {
                    DB::table('access_levels')->insert([
                        'id' => (string) Str::ulid(), 'code' => $code, 'name' => $name,
                        'description' => 'Purchasing V2 Finance separation-of-duties level; no automatic permissions.',
                        'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            foreach (Catalog::permissions() as $permission) {
                if (!DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert([
                        'name' => $permission, 'guard_name' => 'web',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
            foreach (Catalog::menus() as $definition) {
                $found = DB::table('access_menus')->where('code', $definition['code'])->first();
                if ($found) {
                    // Never repoint/overwrite operator-maintained settings or collide with foreign catalogs.
                    if ((string) $found->portal_id !== $portalId) {
                        throw new RuntimeException('I03 menu code collision: ' . $definition['code']);
                    }
                    foreach (['permission_view', 'permission_create', 'permission_update'] as $column) {
                        if (($found->{$column} ?? null) !== $definition[$column]) {
                            throw new RuntimeException('I03 menu permission mismatch: ' . $definition['code']);
                        }
                    }
                    continue;
                }
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(), 'portal_id' => $portalId,
                    'code' => $definition['code'], 'name' => $definition['name'],
                    'path' => $definition['path'], 'sort_order' => $definition['sort_order'],
                    'permission_view' => $definition['permission_view'],
                    'permission_create' => $definition['permission_create'],
                    'permission_update' => $definition['permission_update'],
                    'permission_delete' => $definition['permission_delete'],
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Intentionally NO delete. Permissions and access matrix may already be assigned.
        // Rollback must never delete operator grants. Retire via separately reviewed migration.
    }
};
