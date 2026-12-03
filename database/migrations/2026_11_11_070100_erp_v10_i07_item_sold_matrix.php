<?php

declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Add menu catalog and Spatie definition, without auto-granting any role or user. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions', 'cogs_sale_consumptions',
            'cogs_sale_consumption_items', 'cogs_v10_i06_outlet_rollouts'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException('ERP V10 I07 prerequisite missing: '.$table);
        }
        DB::transaction(static function (): void {
            $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
            if (! $portal) throw new RuntimeException('ERP V10 I07: missing I01 COGS portal.');
            $name = 'v10.cogs.item_sold.view';
            if (! DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert(['name' => $name, 'guard_name' => 'web',
                    'created_at' => now(), 'updated_at' => now()]);
            }
            $code = 'erp-v10-cogs-item-sold'; $path = '/portal/cogs/item-sold';
            $menu = DB::table('access_menus')->where('code', $code)->first();
            if ($menu && ((string) $menu->portal_id !== (string) $portal->id
                || (string) $menu->path !== $path || (string) $menu->permission_view !== $name
                || ! (bool) $menu->is_active)) {
                throw new RuntimeException('ERP V10 I07: Access Matrix item-sold menu collision.');
            }
            if (! $menu) DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => (string) $portal->id,
                'code' => $code, 'name' => 'Item Sold', 'path' => $path, 'sort_order' => 40,
                'permission_view' => $name, 'permission_create' => null,
                'permission_update' => null, 'permission_delete' => null,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Do not destroy existing production permissions or role/level assignments.
    }
};
