<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Additive Access Matrix menu; new grants remain disabled until an admin enables them. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_purchase_orders', 'fnb_os_purchase_order_items',
            'fnb_os_goods_receipt_items', 'access_portals', 'access_menus', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Menu Rekap per Item memerlukan tabel {$table}.");
            }
        }

        $portalId = DB::table('access_portals')->where('code', 'outlet-shopping')->value('id');
        if (! $portalId) throw new RuntimeException('Portal FnB Purchasing (outlet-shopping) belum terdaftar.');
        $now = now();
        $view = 'outlet_shopping.item_supplier_recap.view';
        $export = 'outlet_shopping.item_supplier_recap.export';
        foreach ([$view, $export] as $name) {
            if (! DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert([
                    'name' => $name, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        $code = 'fnb-item-supplier-recap';
        $path = '/fnb-purchasing/outlet-shopping/rekap-item';
        $existing = DB::table('access_menus')->where('code', $code)->first();
        if ($existing && ((string) $existing->portal_id !== (string) $portalId
            || (string) $existing->path !== $path)) {
            throw new RuntimeException('Kode Rekap per Item sudah dipakai untuk menu berbeda.');
        }
        if (! $existing) {
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => $portalId,
                'code' => $code, 'name' => 'Rekap per Item', 'path' => $path,
                'sort_order' => 66, 'permission_view' => $view,
                'permission_create' => $export, 'permission_update' => null,
                'permission_delete' => null, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Non-destructive: preserve grants and historical PO/GR audit data.
    }
};
