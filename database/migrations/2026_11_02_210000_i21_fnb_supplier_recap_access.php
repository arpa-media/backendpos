<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * I21 additive, opt-in Access Matrix registration. No alteration of PO/GR data.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_purchase_orders', 'access_portals', 'access_menus', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("I21 membutuhkan tabel {$table} dari baseline FnB Outlet Shopping.");
            }
        }

        $portalId = DB::table('access_portals')->where('code', 'outlet-shopping')->value('id');
        if (! $portalId) {
            throw new RuntimeException('I21: portal FnB Outlet Shopping tidak ditemukan pada Access Matrix.');
        }

        $now = now();
        foreach (['outlet_shopping.supplier_recap.view', 'outlet_shopping.supplier_recap.export'] as $name) {
            if (! DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert([
                    'name' => $name, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        $code = 'i21-fnb-supplier-recap';
        $path = '/fnb-purchasing/outlet-shopping/rekap-supplier';
        $old = DB::table('access_menus')->where('code', $code)->first();
        if ($old && ((string) $old->portal_id !== (string) $portalId
            || (string) $old->path !== $path)) {
            throw new RuntimeException('I21: kode menu Rekap Supplier sudah digunakan mapping lain.');
        }

        if (! $old) {
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(),
                'portal_id' => $portalId,
                'code' => $code,
                'name' => 'Rekap Supplier',
                'path' => $path,
                'sort_order' => 65,
                'permission_view' => 'outlet_shopping.supplier_recap.view',
                // Convention of existing Recap Order: Create column = Export.
                'permission_create' => 'outlet_shopping.supplier_recap.export',
                'permission_update' => null,
                'permission_delete' => null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Non-destructive: do not automatically remove permissions or user grants.
    }
};
