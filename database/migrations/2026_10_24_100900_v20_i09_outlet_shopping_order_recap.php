<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Additive Access Matrix only: existing I05 `(outlet_id,status,request_date)` index is reused. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_requests', 'fnb_os_request_items', 'fnb_os_purchase_orders',
            'fnb_os_purchase_order_items', 'access_portals', 'access_menus', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException(
                "V20-I09 requires {$table}; apply V20-I01..I08 first."
            );
        }
        $portal = DB::table('access_portals')->where('code', 'outlet-shopping')->value('id');
        if (! $portal) throw new RuntimeException('Portal Outlet Shopping V20-I01 belum tersedia.');
        $view = 'outlet_shopping.recap.view';
        $export = 'outlet_shopping.recap.export';
        $now = now();
        foreach ([$view, $export] as $permission) {
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert([
                    'name' => $permission, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $code = 'v20-i09-fnb-order-recap';
        $path = '/fnb-purchasing/outlet-shopping/rekap-order';
        $old = DB::table('access_menus')->where('code', $code)->first();
        if ($old && ((string) $old->portal_id !== (string) $portal || (string) $old->path !== $path)) {
            throw new RuntimeException('Access Matrix Rekap Order V20-I09 terpakai mapping lain.');
        }
        if (! $old) DB::table('access_menus')->insert([
            'id' => (string) Str::ulid(), 'portal_id' => $portal,
            'code' => $code, 'name' => 'Rekap Order', 'path' => $path,
            'sort_order' => 60, 'permission_view' => $view,
            'permission_create' => $export, 'permission_update' => null,
            'permission_delete' => null, 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // No destructive down; retains menu registration and reporting data.
    }
};
