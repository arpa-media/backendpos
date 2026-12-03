<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** V21-I06: stage physical receiving before Purchasing GR completion / stock posting. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_goods_receipts', 'fnb_os_goods_receipt_items', 'fnb_os_purchase_orders',
            'fnb_os_gr_evidences', 'access_menus', 'access_portals', 'permissions'] as $name) {
            if (! Schema::hasTable($name)) throw new RuntimeException("I06 requires {$name}; jalankan migrasi Outlet Shopping baseline.");
        }

        $needMode = ! Schema::hasColumn('fnb_os_goods_receipts', 'receiving_mode');
        $needConfirmed = ! Schema::hasColumn('fnb_os_goods_receipts', 'receiving_confirmed_at');
        if ($needMode || $needConfirmed) {
            Schema::table('fnb_os_goods_receipts', function (Blueprint $table) use ($needMode, $needConfirmed): void {
                if ($needMode) $table->string('receiving_mode', 20)->default('legacy');
                if ($needConfirmed) $table->timestamp('receiving_confirmed_at')->nullable();
            });
        }

        if (! Schema::hasTable('fnb_os_receiving_batches')) {
            Schema::create('fnb_os_receiving_batches', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('gr_id');
                $table->string('outlet_id', 36);
                $table->string('batch_key', 64);
                $table->unsignedInteger('batch_no');
                $table->string('mode', 16);
                $table->string('payload_hash', 64);
                $table->date('receipt_date');
                $table->string('received_by_user_id', 36)->nullable();
                $table->timestamps();
                $table->unique(['gr_id', 'batch_key'], 'os_recv_retry_uq');
                $table->unique(['gr_id', 'batch_no'], 'os_recv_batch_no_uq');
                $table->index(['outlet_id', 'created_at'], 'os_recv_outlet_idx');
                $table->foreign('gr_id', 'os_recv_gr_fk')->references('id')->on('fnb_os_goods_receipts')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('fnb_os_receiving_batch_items')) {
            Schema::create('fnb_os_receiving_batch_items', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('batch_id');
                $table->ulid('gr_item_id');
                $table->decimal('qty_delta_uom', 18, 4)->default(0);
                $table->string('short_reason', 1000)->nullable();
                $table->json('proof_ids');
                $table->timestamps();
                $table->unique(['batch_id', 'gr_item_id'], 'os_recv_item_uq');
                $table->foreign('batch_id', 'os_recv_item_batch_fk')->references('id')->on('fnb_os_receiving_batches')->restrictOnDelete();
                $table->foreign('gr_item_id', 'os_recv_item_gr_fk')->references('id')->on('fnb_os_goods_receipt_items')->restrictOnDelete();
            });
        }

        $portalId = DB::table('access_portals')->where('code', 'inventory')->value('id');
        if (! $portalId) throw new RuntimeException('Portal Stock Inventory tidak ditemukan.');
        $permissions = ['outlet_shopping.receiving.view', 'outlet_shopping.receiving.manage', 'outlet_shopping.receiving.confirm'];
        $now = now();
        foreach ($permissions as $permission) {
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert([
                    'name' => $permission, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $code = 'v21-i06-receiving-shopping';
        $path = '/stock-inventory/receiving-shopping';
        $existing = DB::table('access_menus')->where('code', $code)->first();
        if ($existing && ((string) $existing->path !== $path || (string) $existing->portal_id !== (string) $portalId)) {
            throw new RuntimeException('Menu I06 bentrok dengan mapping Access Matrix existing.');
        }
        if (! $existing) {
            $after = DB::table('access_menus')->where('portal_id', $portalId)
                ->where('path', '/stock-inventory/outlet-shopping')->value('sort_order');
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => $portalId, 'code' => $code,
                'name' => 'Receiving Shopping', 'path' => $path,
                'sort_order' => $after === null ? 210 : (int) $after + 1,
                'permission_view' => $permissions[0],
                'permission_create' => $permissions[1],
                'permission_update' => $permissions[1],
                'permission_delete' => $permissions[2],
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        // No implicit role assignment; configure permissions in Access Matrix.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Non-destructive: keep original evidence, receiving history, and financial references.
    }
};
