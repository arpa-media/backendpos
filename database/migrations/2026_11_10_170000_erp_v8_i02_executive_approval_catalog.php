<?php

declare(strict_types=1);

use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Additive V8 I02 menu/permission catalog. Absolutely NO GRANTS. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'access_levels', 'permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('Missing prerequisite: ' . $table);
        }
        DB::transaction(static function (): void {
            $now = now();
            $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
                ->where('is_active', true)->first(['id']);
            if (!$portal) throw new RuntimeException('PRv2 portal must exist and be active before ERP V8 I02 migration.');
            // An Executive/Executive access level is a distinct level. No Matrix grants given.
            if (!DB::table('access_levels')->where('code', 'EXECUTIVE')->exists()) {
                DB::table('access_levels')->insert([
                    'id' => (string) Str::ulid(), 'code' => 'EXECUTIVE', 'name' => 'Executive',
                    'description' => 'Executive source-chamber approval level; access requires explicit Access Matrix grants.',
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            foreach (Catalog::newPermissions() as $permission) {
                if (!DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert([
                        'name' => $permission, 'guard_name' => 'web',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
            // V7 migration registers the other seven + Warehouse. Create only
            // absent catalog rows; never rewrite menu settings or role/level grants.
            foreach (Catalog::newMenus() as $definition) {
                $menu = DB::table('access_menus')->where('code', $definition['code'])->first();
                if ($menu) {
                    if ((string) $menu->portal_id !== (string) $portal->id
                        || (string) ($menu->permission_view ?? '') !== (string) ($definition['permission_view'] ?? '')
                        || (string) ($menu->permission_update ?? '') !== (string) ($definition['permission_update'] ?? '')) {
                        throw new RuntimeException('ERP V8 I02 existing menu collision: ' . $definition['code']);
                    }
                    continue;
                }
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(), 'portal_id' => $portal->id,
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
        // Never drop user/operator-maintained Matrix or permission catalog data.
    }
};
