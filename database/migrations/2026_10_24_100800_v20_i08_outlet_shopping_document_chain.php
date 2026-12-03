<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Access Matrix only; I08 archive reads immutable existing snapshots/events. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_requests', 'fnb_os_purchase_orders', 'fnb_os_approved_documents',
            'fnb_os_po_message_events', 'fnb_os_po_invoices', 'fnb_os_goods_receipts',
            'fnb_os_gr_batches', 'fnb_os_gr_evidences', 'fnb_os_gr_events',
            'access_portals', 'access_menus', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException(
                "V20-I08 requires table {$table}; apply I01..I07 first."
            );
        }
        $portalId = DB::table('access_portals')->where('code', 'outlet-shopping')->value('id');
        if (! $portalId) throw new RuntimeException('Outlet Shopping portal not installed.');
        $view = 'outlet_shopping.documents.view';
        $download = 'outlet_shopping.documents.download';
        $now = now();
        foreach ([$view, $download] as $permission) {
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert([
                    'name' => $permission, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $code = 'v20-i08-fnb-document-chain';
        $path = '/fnb-purchasing/outlet-shopping/document-chain';
        $old = DB::table('access_menus')->where('code', $code)->first();
        if ($old && ((string) $old->portal_id !== (string) $portalId || (string) $old->path !== $path)) {
            throw new RuntimeException('I08 document-chain menu code conflicts with another Access Matrix row.');
        }
        if (! $old) DB::table('access_menus')->insert([
            'id' => (string) Str::ulid(), 'portal_id' => $portalId,
            'code' => $code, 'name' => 'Arsip Dokumen & Timeline', 'path' => $path,
            'sort_order' => 55, 'permission_view' => $view,
            'permission_create' => null, 'permission_update' => $download,
            'permission_delete' => null, 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        // No role grants: operator must be explicitly authorized by Access Matrix.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Retain audit permissions/menu and never remove historical documents on rollback.
    }
};
