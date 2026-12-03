<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Additive I07: partial outlet receiving with per-line private proof, canonical stock delta and Finance outbox. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_goods_receipts', 'fnb_os_goods_receipt_items', 'fnb_os_purchase_orders',
            'fnb_os_purchase_order_items', 'stk_goods_receipts', 'stk_goods_receipt_items',
            'stk_inventory_movements', 'stk_inventory_balances', 'access_menus',
            'access_portals', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException("V20-I07 requires {$table} (apply V20-I01..I06 and Stock Inventory baseline).");
        }

        $grColumns = ['completed_at', 'completed_by_user_id', 'last_received_at'];
        $grMissing = array_values(array_filter($grColumns,
            static fn (string $col) => ! Schema::hasColumn('fnb_os_goods_receipts', $col)));
        if ($grMissing !== []) Schema::table('fnb_os_goods_receipts', function (Blueprint $table) use ($grMissing): void {
            if (in_array('completed_at', $grMissing, true)) $table->timestamp('completed_at')->nullable();
            if (in_array('completed_by_user_id', $grMissing, true)) $table->string('completed_by_user_id', 36)->nullable();
            if (in_array('last_received_at', $grMissing, true)) $table->timestamp('last_received_at')->nullable();
        });
        $lineColumns = ['last_received_at', 'short_close_reason'];
        $lineMissing = array_values(array_filter($lineColumns,
            static fn (string $col) => ! Schema::hasColumn('fnb_os_goods_receipt_items', $col)));
        if ($lineMissing !== []) Schema::table('fnb_os_goods_receipt_items', function (Blueprint $table) use ($lineMissing): void {
            if (in_array('last_received_at', $lineMissing, true)) $table->timestamp('last_received_at')->nullable();
            if (in_array('short_close_reason', $lineMissing, true)) $table->string('short_close_reason', 1000)->nullable();
        });
        if (! Schema::hasTable('fnb_os_gr_evidences')) {
            Schema::create('fnb_os_gr_evidences', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('gr_id');
                $table->ulid('gr_item_id');
                $table->string('outlet_id', 36);
                $table->string('client_upload_key', 64);
                $table->string('storage_disk', 24)->default('local');
                $table->string('storage_path', 500);
                $table->string('original_name', 190);
                $table->string('mime_type', 100);
                $table->unsignedBigInteger('byte_size');
                $table->string('sha256', 64);
                $table->string('uploaded_by_user_id', 36)->nullable();
                $table->timestamp('uploaded_at');
                $table->timestamps();
                $table->unique(['gr_item_id', 'client_upload_key'], 'os_gr_proof_retry_uq');
                $table->index(['gr_id', 'outlet_id'], 'os_gr_proof_scope_idx');
                $table->foreign('gr_id', 'os_gr_proof_gr_fk')->references('id')->on('fnb_os_goods_receipts')->restrictOnDelete();
                $table->foreign('gr_item_id', 'os_gr_proof_item_fk')->references('id')->on('fnb_os_goods_receipt_items')->restrictOnDelete();
            });
        }
        if (! Schema::hasTable('fnb_os_gr_batches')) {
            Schema::create('fnb_os_gr_batches', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('gr_id');
                $table->string('outlet_id', 36);
                $table->string('batch_key', 64);
                $table->unsignedInteger('batch_no');
                $table->string('mode', 16);
                $table->string('payload_hash', 64);
                $table->string('status', 24)->default('posted');
                $table->date('receipt_date');
                $table->ulid('stock_receipt_id')->nullable();
                $table->string('received_by_user_id', 36)->nullable();
                $table->timestamp('posted_at');
                $table->timestamps();
                $table->unique(['gr_id', 'batch_key'], 'os_gr_batch_retry_uq');
                $table->unique(['gr_id', 'batch_no'], 'os_gr_batch_no_uq');
                $table->unique('stock_receipt_id', 'os_gr_stock_receipt_uq');
                $table->foreign('gr_id', 'os_gr_batch_gr_fk')->references('id')->on('fnb_os_goods_receipts')->restrictOnDelete();
                $table->foreign('stock_receipt_id', 'os_gr_batch_stk_fk')->references('id')->on('stk_goods_receipts')->restrictOnDelete();
            });
        }
        if (! Schema::hasTable('fnb_os_gr_batch_items')) {
            Schema::create('fnb_os_gr_batch_items', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('batch_id');
                $table->ulid('gr_item_id');
                $table->decimal('qty_delta_uom', 18, 4)->default(0);
                $table->decimal('qty_delta_base', 20, 4)->default(0);
                $table->string('short_reason', 1000)->nullable();
                $table->json('proof_ids');
                $table->timestamps();
                $table->unique(['batch_id', 'gr_item_id'], 'os_gr_batch_item_uq');
                $table->foreign('batch_id', 'os_gr_bitem_batch_fk')->references('id')->on('fnb_os_gr_batches')->restrictOnDelete();
                $table->foreign('gr_item_id', 'os_gr_bitem_line_fk')->references('id')->on('fnb_os_goods_receipt_items')->restrictOnDelete();
            });
        }
        if (! Schema::hasTable('fnb_os_gr_events')) {
            Schema::create('fnb_os_gr_events', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('gr_id');
                $table->string('event_code', 50);
                $table->string('actor_user_id', 36)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->index(['gr_id', 'created_at'], 'os_gr_timeline_idx');
                $table->foreign('gr_id', 'os_gr_evt_gr_fk')->references('id')->on('fnb_os_goods_receipts')->restrictOnDelete();
            });
        }
        if (! Schema::hasTable('fnb_os_gr_finance_outbox')) {
            Schema::create('fnb_os_gr_finance_outbox', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('gr_id');
                $table->string('outlet_id', 36);
                $table->string('event_code', 64);
                $table->string('status', 24)->default('pending');
                $table->json('payload_snapshot');
                $table->unsignedInteger('attempts')->default(0);
                $table->string('finance_journal_id', 64)->nullable();
                $table->timestamps();
                $table->unique(['gr_id', 'event_code'], 'os_gr_fin_event_uq');
                $table->index(['status', 'created_at'], 'os_gr_fin_pending_idx');
                $table->foreign('gr_id', 'os_gr_fin_gr_fk')->references('id')->on('fnb_os_goods_receipts')->restrictOnDelete();
            });
        }

        $portalId = DB::table('access_portals')->where('code', 'outlet-shopping')->value('id');
        if (! $portalId) throw new RuntimeException('V20-I07 requires Outlet Shopping portal from I01.');
        $now = now();
        foreach (['outlet_shopping.gr.view', 'outlet_shopping.gr.receive', 'outlet_shopping.gr.complete'] as $permission) {
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert(['name' => $permission, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        $code = 'v20-i07-fnb-goods-receipt';
        $path = '/fnb-purchasing/outlet-shopping/goods-receipts';
        $existing = DB::table('access_menus')->where('code', $code)->first();
        if ($existing && ((string) $existing->portal_id !== (string) $portalId || (string) $existing->path !== $path)) {
            throw new RuntimeException('V20-I07 Access Matrix GR menu conflicts with another mapping.');
        }
        if (! $existing) {
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => $portalId, 'code' => $code,
                'name' => 'Goods Receipt', 'path' => $path, 'sort_order' => 50,
                'permission_view' => 'outlet_shopping.gr.view',
                'permission_create' => 'outlet_shopping.gr.receive',
                'permission_update' => 'outlet_shopping.gr.receive',
                'permission_delete' => 'outlet_shopping.gr.complete',
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        // Explicitly NO role grants. The Access Matrix owner chooses receiving/closing privileges.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Preserve evidence, receipts, stock delta and pending Finance events; no destructive rollback.
    }
};
