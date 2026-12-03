<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** V20-I06: PO approval, invoice-backed realization, completed PO and exactly one draft GR. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_purchase_orders', 'fnb_os_purchase_order_items',
            'fnb_os_requests', 'fnb_os_approved_documents',
            'access_menus', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("V20-I06 requires {$table} from V20-I01..I05.");
            }
        }

        $poColumns = ['approved_at', 'approved_by_user_id', 'approval_key',
            'realizing_at', 'completed_at', 'completed_by_user_id', 'completion_key',
            'completion_hash', 'amount_subtotal_idr', 'tax_idr', 'shipping_idr',
            'discount_idr', 'amount_grand_total_idr'];
        $poMissing = array_values(array_filter($poColumns,
            static fn (string $column) => ! Schema::hasColumn('fnb_os_purchase_orders', $column)));
        if ($poMissing !== []) {
            Schema::table('fnb_os_purchase_orders', function (Blueprint $table) use ($poMissing): void {
                if (in_array('approved_at', $poMissing, true)) $table->timestamp('approved_at')->nullable();
                if (in_array('approved_by_user_id', $poMissing, true)) $table->string('approved_by_user_id', 36)->nullable();
                if (in_array('approval_key', $poMissing, true)) $table->string('approval_key', 64)->nullable();
                if (in_array('realizing_at', $poMissing, true)) $table->timestamp('realizing_at')->nullable();
                if (in_array('completed_at', $poMissing, true)) $table->timestamp('completed_at')->nullable();
                if (in_array('completed_by_user_id', $poMissing, true)) $table->string('completed_by_user_id', 36)->nullable();
                if (in_array('completion_key', $poMissing, true)) $table->string('completion_key', 64)->nullable();
                if (in_array('completion_hash', $poMissing, true)) $table->string('completion_hash', 64)->nullable();
                if (in_array('amount_subtotal_idr', $poMissing, true)) $table->decimal('amount_subtotal_idr', 20, 0)->nullable();
                if (in_array('tax_idr', $poMissing, true)) $table->decimal('tax_idr', 20, 0)->default(0);
                if (in_array('shipping_idr', $poMissing, true)) $table->decimal('shipping_idr', 20, 0)->default(0);
                if (in_array('discount_idr', $poMissing, true)) $table->decimal('discount_idr', 20, 0)->default(0);
                if (in_array('amount_grand_total_idr', $poMissing, true)) $table->decimal('amount_grand_total_idr', 20, 0)->nullable();
            });
        }

        $itemColumns = ['actual_unit_price_idr', 'actual_line_total_idr', 'price_note'];
        $itemMissing = array_values(array_filter($itemColumns,
            static fn (string $column) => ! Schema::hasColumn('fnb_os_purchase_order_items', $column)));
        if ($itemMissing !== []) {
            Schema::table('fnb_os_purchase_order_items', function (Blueprint $table) use ($itemMissing): void {
                if (in_array('actual_unit_price_idr', $itemMissing, true)) $table->decimal('actual_unit_price_idr', 20, 0)->nullable();
                if (in_array('actual_line_total_idr', $itemMissing, true)) $table->decimal('actual_line_total_idr', 20, 0)->nullable();
                if (in_array('price_note', $itemMissing, true)) $table->string('price_note', 1000)->nullable();
            });
        }

        if (! Schema::hasTable('fnb_os_po_invoices')) {
            Schema::create('fnb_os_po_invoices', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('po_id');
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
                $table->unique(['po_id', 'client_upload_key'], 'fnb_os_inv_retry_uq');
                $table->index(['outlet_id', 'po_id'], 'fnb_os_inv_outlet_po_idx');
                $table->foreign('po_id', 'fnb_os_inv_po_fk')
                    ->references('id')->on('fnb_os_purchase_orders')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('fnb_os_po_execution_events')) {
            Schema::create('fnb_os_po_execution_events', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('po_id');
                $table->string('event_code', 48);
                $table->string('actor_user_id', 36)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->index(['po_id', 'created_at'], 'fnb_os_exec_timeline_idx');
                $table->foreign('po_id', 'fnb_os_exec_po_fk')
                    ->references('id')->on('fnb_os_purchase_orders')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('fnb_os_goods_receipts')) {
            Schema::create('fnb_os_goods_receipts', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('po_id');
                $table->ulid('request_id');
                $table->string('outlet_id', 36);
                $table->string('gr_number', 80);
                $table->string('status', 32)->default('draft');
                $table->unsignedInteger('lock_version')->default(1);
                $table->string('created_by_user_id', 36)->nullable();
                $table->timestamps();
                $table->unique('po_id', 'fnb_os_gr_po_uq');
                $table->unique('gr_number', 'fnb_os_gr_number_uq');
                $table->index(['outlet_id', 'status'], 'fnb_os_gr_outlet_status_idx');
                $table->foreign('po_id', 'fnb_os_gr_po_fk')
                    ->references('id')->on('fnb_os_purchase_orders')->restrictOnDelete();
                $table->foreign('request_id', 'fnb_os_gr_req_fk')
                    ->references('id')->on('fnb_os_requests')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('fnb_os_goods_receipt_items')) {
            Schema::create('fnb_os_goods_receipt_items', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('gr_id');
                $table->ulid('po_item_id');
                $table->string('sku_id', 36);
                $table->string('uom_id', 36);
                $table->decimal('qty_expected_uom', 18, 4);
                $table->decimal('qty_received_uom', 18, 4)->default(0);
                $table->decimal('qty_received_base', 20, 4)->default(0);
                $table->string('status', 32)->default('pending');
                $table->timestamps();
                $table->unique('po_item_id', 'fnb_os_gr_item_po_uq');
                $table->foreign('gr_id', 'fnb_os_gr_item_gr_fk')
                    ->references('id')->on('fnb_os_goods_receipts')->restrictOnDelete();
                $table->foreign('po_item_id', 'fnb_os_gr_item_po_fk')
                    ->references('id')->on('fnb_os_purchase_order_items')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('fnb_os_po_finance_outbox')) {
            Schema::create('fnb_os_po_finance_outbox', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('po_id');
                $table->string('outlet_id', 36);
                $table->string('event_code', 64);
                $table->string('status', 24)->default('pending');
                $table->decimal('amount_idr', 20, 0);
                $table->json('payload_snapshot');
                $table->unsignedInteger('attempts')->default(0);
                $table->string('finance_journal_id', 64)->nullable();
                $table->timestamps();
                $table->unique(['po_id', 'event_code'], 'fnb_os_fin_po_event_uq');
                $table->index(['status', 'created_at'], 'fnb_os_fin_queue_idx');
                $table->foreign('po_id', 'fnb_os_fin_po_fk')
                    ->references('id')->on('fnb_os_purchase_orders')->restrictOnDelete();
            });
        }

        $now = now();
        foreach (['outlet_shopping.po.approve', 'outlet_shopping.po.complete'] as $permission) {
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert([
                    'name' => $permission, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $menu = DB::table('access_menus')->where('code', 'v20-i05-fnb-purchase-orders')->first();
        if (! $menu || (string) $menu->permission_update !== 'outlet_shopping.po.manage') {
            throw new RuntimeException('V20-I06 requires I05 PO Access Matrix (Edit=manage) unchanged.');
        }
        if ($menu->permission_create && $menu->permission_create !== 'outlet_shopping.po.approve') {
            throw new RuntimeException('PO Access Matrix Create permission differs from V20-I06.');
        }
        if ($menu->permission_delete && $menu->permission_delete !== 'outlet_shopping.po.complete') {
            throw new RuntimeException('PO Access Matrix Delete permission differs from V20-I06.');
        }
        DB::table('access_menus')->where('id', $menu->id)->update([
            'permission_create' => 'outlet_shopping.po.approve',
            'permission_delete' => 'outlet_shopping.po.complete',
            'updated_at' => $now,
        ]);
        // No automatic grants to role/squad; all actions remain default-deny.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Non-destructive by design: invoice evidence, PO, GR and Finance pending events retained.
    }
};
