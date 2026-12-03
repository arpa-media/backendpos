<?php

declare(strict_types=1);

use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** ERP V6 I04: expand-only cross-chamber menu and permissions; ZERO automatic grants. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['access_menus', 'access_portals', 'permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('PRv2 I04 table missing: ' . $table);
        }
        $definition = Catalog::menus()['pur-v2-approval-executive-cross-chamber'];
        DB::transaction(static function () use ($definition): void {
            $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
                ->where('is_active', true)->first(['id']);
            if ($portal === null) throw new RuntimeException('PRv2 Access Matrix portal is not registered.');
            $now = now();
            foreach ([$definition['permission_view'], $definition['permission_update']] as $permission) {
                if (!DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert(['name' => $permission, 'guard_name' => 'web',
                        'created_at' => $now, 'updated_at' => $now]);
                }
            }
            $existing = DB::table('access_menus')->where('code', $definition['code'])->first();
            if ($existing !== null) {
                if ((string) $existing->portal_id !== (string) $portal->id
                    || (string) $existing->permission_view !== $definition['permission_view']
                    || (string) $existing->permission_update !== $definition['permission_update']) {
                    throw new RuntimeException('PRv2 I04 permission/menu collision; no existing grants changed.');
                }
                return; // Reapply must preserve operator labels, paths and grants.
            }
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => $portal->id,
                'code' => $definition['code'], 'name' => $definition['name'],
                'path' => $definition['path'], 'sort_order' => $definition['sort_order'],
                'permission_view' => $definition['permission_view'],
                'permission_create' => null, 'permission_update' => $definition['permission_update'],
                'permission_delete' => null, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Intentionally do not delete entitlements or role/user grants.
    }
};
