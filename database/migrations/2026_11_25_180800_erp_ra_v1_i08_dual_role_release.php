<?php

declare(strict_types=1);

use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * ERP-RA-V1-I08: register an ACTION entitlement in the existing PRv2 Access Matrix.
 * No automatic role/level/user grant. Migration down() deliberately preserves grants.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions',
            'access_role_menu_permissions', 'access_role_portal_permissions'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException("I08: Access Matrix prerequisite missing: {$table}");
            }
        }

        DB::transaction(static function (): void {
            $portal = DB::table('access_portals')
                ->where('code', Catalog::PORTAL_CODE)->where('is_active', true)
                ->lockForUpdate()->first(['id']);
            if (!$portal) {
                throw new RuntimeException('I08: Pengajuan Dana V2 Access Matrix portal not active.');
            }
            $definition = Catalog::menus()['pur-v2-finance-transfer-release'];
            $found = DB::table('access_menus')
                ->where('code', $definition['code'])->lockForUpdate()->first();
            if ($found) {
                if ((string) $found->portal_id !== (string) $portal->id || !(bool) $found->is_active) {
                    throw new RuntimeException('I08: Transfer Release menu collision/inactive; manual audit required.');
                }
                foreach (['permission_view', 'permission_create', 'permission_update', 'permission_delete'] as $column) {
                    if (($found->{$column} ?? null) !== $definition[$column]) {
                        throw new RuntimeException('I08: Existing Transfer Release permission mapping differs.');
                    }
                }
            }

            $now = now();
            foreach ([$definition['permission_view'], $definition['permission_update']] as $name) {
                if (!DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert([
                        'name' => $name, 'guard_name' => 'web',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
            if (!$found) {
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(), 'portal_id' => (string) $portal->id,
                    'code' => $definition['code'], 'name' => $definition['name'],
                    'path' => $definition['path'], 'sort_order' => $definition['sort_order'],
                    'permission_view' => $definition['permission_view'],
                    'permission_create' => $definition['permission_create'],
                    'permission_update' => $definition['permission_update'],
                    'permission_delete' => $definition['permission_delete'],
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            // No access_role_* rows or Spatie role/user pivots are written here.
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // NEVER delete Access Matrix grants or Spatie permissions in a code rollback.
        // Operator can disable the menu explicitly after an access review.
    }
};
