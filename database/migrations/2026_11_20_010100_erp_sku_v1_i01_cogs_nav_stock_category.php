<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * ERP-SKU-V1 I01 — move the existing UoM Matrix menu, preserving menu ID,
 * role/level grants, all Spatie pivots, and legacy API permissions.
 */
return new class extends Migration {
    private const MENU_CODE = 'cogs-uom-conversion';
    private const OLD_PATH = '/cogs/uom-conversions';
    private const NEW_PATH = '/portal/cogs/uom-conversions';

    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'stk_categories', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("ERP-SKU-V1 I01: {$table} missing; SAFE STOP.");
            }
        }

        DB::transaction(function (): void {
            $cogs = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
            $warehouse = DB::table('access_portals')->where('code', 'warehouse')->where('is_active', true)->first();
            if (! $cogs || ! $warehouse) {
                throw new RuntimeException('ERP-SKU-V1 I01: requires active COGS and legacy warehouse portals.');
            }

            $menu = DB::table('access_menus')->where('code', self::MENU_CODE)->lockForUpdate()->first();
            if (! $menu) {
                throw new RuntimeException('ERP-SKU-V1 I01: legacy UOM Conversion menu missing; SAFE STOP.');
            }
            $source = (string) $menu->portal_id === (string) $warehouse->id
                && (string) $menu->path === self::OLD_PATH;
            $alreadyMoved = (string) $menu->portal_id === (string) $cogs->id
                && (string) $menu->path === self::NEW_PATH;
            if (! $source && ! $alreadyMoved) {
                throw new RuntimeException('ERP-SKU-V1 I01: unexpected UOM menu owner/path; SAFE STOP.');
            }
            foreach (['view', 'create', 'update', 'delete'] as $action) {
                $field = match ($action) {
                    'view' => 'permission_view',
                    'create' => 'permission_create',
                    'update' => 'permission_update',
                    'delete' => 'permission_delete',
                };
                if ((string) ($menu->{$field} ?? '') !== 'cogs.uom_conversion.'.$action) {
                    throw new RuntimeException("ERP-SKU-V1 I01: unexpected {$field}; SAFE STOP.");
                }
                if (! DB::table('permissions')->where('name', 'cogs.uom_conversion.'.$action)
                    ->where('guard_name', 'web')->exists()) {
                    throw new RuntimeException("ERP-SKU-V1 I01: permission {$action} missing; SAFE STOP.");
                }
            }
            if (DB::table('access_menus')->where('code', '!=', self::MENU_CODE)
                ->where('path', self::NEW_PATH)->exists()) {
                throw new RuntimeException('ERP-SKU-V1 I01: new UOM menu path already belongs to another menu.');
            }

            if ($source) {
                DB::table('access_menus')->where('id', $menu->id)->update([
                    'portal_id' => $cogs->id,
                    'path' => self::NEW_PATH,
                    'sort_order' => 40,
                    'updated_at' => now(),
                ]);
            }

            $byCode = DB::table('stk_categories')->whereRaw('LOWER(code) = ?', ['kol-bar'])
                ->lockForUpdate()->first();
            $byName = DB::table('stk_categories')->whereRaw('LOWER(name) = ?', ['kolom bar'])
                ->lockForUpdate()->first();
            if ($byCode && strcasecmp((string) $byCode->name, 'Kolom Bar') !== 0) {
                throw new RuntimeException('ERP-SKU-V1 I01: Kol-Bar code already belongs to another category.');
            }
            if ($byName && (! $byCode || (string) $byName->id !== (string) $byCode->id)) {
                throw new RuntimeException('ERP-SKU-V1 I01: Kolom Bar name has a different code; SAFE STOP.');
            }
            if ($byCode) {
                DB::table('stk_categories')->where('id', $byCode->id)->update([
                    'code' => 'Kol-Bar',
                    'name' => 'Kolom Bar',
                    'is_active' => true,
                    'deleted_at' => null,
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('stk_categories')->insert([
                    'id' => (string) Str::ulid(),
                    'code' => 'Kol-Bar',
                    'name' => 'Kolom Bar',
                    'description' => 'Kategori stok BAR untuk master SKU.',
                    'sort_order' => 15,
                    'is_active' => true,
                    'created_by_user_id' => null,
                    'updated_by_user_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                    'deleted_at' => null,
                ]);
            }
        }, 3);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Revert the menu's location without deleting Matrix grants, category,
        // or SKUs that may already reference the new category.
        if (! Schema::hasTable('access_portals') || ! Schema::hasTable('access_menus')) {
            throw new RuntimeException('ERP-SKU-V1 I01 rollback: missing Matrix tables; SAFE STOP.');
        }
        DB::transaction(function (): void {
            $cogs = DB::table('access_portals')->where('code', 'cogs')->first();
            $warehouse = DB::table('access_portals')->where('code', 'warehouse')->first();
            $menu = DB::table('access_menus')->where('code', self::MENU_CODE)->lockForUpdate()->first();
            if (! $cogs || ! $warehouse || ! $menu) {
                throw new RuntimeException('ERP-SKU-V1 I01 rollback: missing portal/menu; SAFE STOP.');
            }
            if ((string) $menu->portal_id === (string) $warehouse->id && (string) $menu->path === self::OLD_PATH) {
                return;
            }
            if ((string) $menu->portal_id !== (string) $cogs->id || (string) $menu->path !== self::NEW_PATH) {
                throw new RuntimeException('ERP-SKU-V1 I01 rollback: menu was changed since apply; SAFE STOP.');
            }
            DB::table('access_menus')->where('id', $menu->id)->update([
                'portal_id' => $warehouse->id,
                'path' => self::OLD_PATH,
                'sort_order' => 20,
                'updated_at' => now(),
            ]);
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
