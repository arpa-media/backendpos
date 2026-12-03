<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** V20-I05: generated approved-request document, one draft PO per outlet/supplier and versioned WA message. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_requests', 'fnb_os_request_items', 'fnb_os_request_decisions',
            'fnb_os_request_decision_items', 'fnb_os_request_events',
            'access_portals', 'access_menus', 'permissions', 'outlets'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("V20-I05 requires {$table}; apply I01–I04 first.");
            }
        }

        if (! Schema::hasTable('fnb_os_approved_documents')) {
            Schema::create('fnb_os_approved_documents', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('decision_id');
                $table->ulid('request_id');
                $table->string('outlet_id', 36);
                $table->string('outlet_name_snapshot', 190);
                $table->string('document_number', 80);
                $table->unsignedInteger('document_version')->default(1);
                $table->string('generated_by_user_id', 36)->nullable();
                $table->timestamp('generated_at');
                $table->timestamps();
                $table->unique('request_id', 'fnb_os_doc_request_uq');
                $table->unique('decision_id', 'fnb_os_doc_decision_uq');
                $table->unique('document_number', 'fnb_os_doc_number_uq');
                $table->foreign('decision_id', 'fnb_os_doc_decision_fk')
                    ->references('id')->on('fnb_os_request_decisions')->restrictOnDelete();
                $table->foreign('request_id', 'fnb_os_doc_request_fk')
                    ->references('id')->on('fnb_os_requests')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('fnb_os_purchase_orders')) {
            Schema::create('fnb_os_purchase_orders', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('decision_id');
                $table->ulid('approved_document_id');
                $table->ulid('request_id');
                $table->string('outlet_id', 36);
                $table->string('outlet_name_snapshot', 190);
                $table->string('supplier_id', 36);
                $table->string('supplier_name_snapshot', 180);
                $table->text('supplier_address_snapshot')->nullable();
                $table->string('supplier_pic_snapshot', 150)->nullable();
                $table->string('supplier_phone_snapshot', 20);
                $table->string('supplier_email_snapshot', 190)->nullable();
                $table->string('po_number', 80);
                $table->date('request_date');
                $table->date('needed_date');
                $table->string('status', 32)->default('draft');
                $table->unsignedInteger('lock_version')->default(1);
                $table->longText('wa_message');
                $table->unsignedInteger('wa_message_version')->default(1);
                $table->timestamp('wa_last_opened_at')->nullable();
                $table->string('generated_by_user_id', 36)->nullable();
                $table->timestamps();
                $table->unique(['decision_id', 'supplier_id'], 'fnb_os_po_dec_supplier_uq');
                $table->unique('po_number', 'fnb_os_po_number_uq');
                $table->index(['outlet_id', 'status', 'request_date'], 'fnb_os_po_list_idx');
                $table->foreign('decision_id', 'fnb_os_po_dec_fk')
                    ->references('id')->on('fnb_os_request_decisions')->restrictOnDelete();
                $table->foreign('approved_document_id', 'fnb_os_po_doc_fk')
                    ->references('id')->on('fnb_os_approved_documents')->restrictOnDelete();
                $table->foreign('request_id', 'fnb_os_po_req_fk')
                    ->references('id')->on('fnb_os_requests')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('fnb_os_purchase_order_items')) {
            Schema::create('fnb_os_purchase_order_items', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('po_id');
                $table->ulid('decision_item_id');
                $table->ulid('request_item_id');
                $table->unsignedSmallInteger('line_no');
                $table->string('sku_id', 36);
                $table->string('sku_code_snapshot', 100);
                $table->string('sku_name_snapshot', 255);
                $table->string('uom_id', 36);
                $table->string('uom_code_snapshot', 50);
                $table->decimal('approved_qty_uom', 18, 4);
                $table->decimal('conversion_factor_snapshot', 18, 8);
                $table->decimal('approved_qty_base', 20, 4);
                $table->timestamps();
                $table->unique('decision_item_id', 'fnb_os_po_item_dec_uq');
                $table->unique(['po_id', 'line_no'], 'fnb_os_po_item_line_uq');
                $table->foreign('po_id', 'fnb_os_po_item_po_fk')
                    ->references('id')->on('fnb_os_purchase_orders')->restrictOnDelete();
                $table->foreign('decision_item_id', 'fnb_os_po_item_dec_fk')
                    ->references('id')->on('fnb_os_request_decision_items')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('fnb_os_po_message_events')) {
            Schema::create('fnb_os_po_message_events', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('po_id');
                $table->string('event_code', 32);
                $table->string('client_event_key', 64)->nullable();
                $table->unsignedInteger('message_version');
                $table->string('message_hash', 64);
                $table->longText('message_snapshot')->nullable();
                $table->string('actor_user_id', 36)->nullable();
                $table->timestamp('occurred_at');
                $table->timestamps();
                $table->index(['po_id', 'occurred_at'], 'fnb_os_po_message_timeline_idx');
                $table->unique('client_event_key', 'fnb_os_po_msg_client_uq');
                $table->foreign('po_id', 'fnb_os_po_message_po_fk')
                    ->references('id')->on('fnb_os_purchase_orders')->restrictOnDelete();
            });
        }

        $portalId = DB::table('access_portals')->where('code', 'outlet-shopping')->value('id');
        if (! $portalId) throw new RuntimeException('V20-I05 requires Outlet Shopping portal from I01.');
        $permissions = ['outlet_shopping.po.view', 'outlet_shopping.po.manage'];
        $now = now();
        foreach ($permissions as $permission) {
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert([
                    'name' => $permission, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $code = 'v20-i05-fnb-purchase-orders';
        $path = '/fnb-purchasing/outlet-shopping/purchase-orders';
        $existing = DB::table('access_menus')->where('code', $code)->first();
        if ($existing && ((string) $existing->portal_id !== (string) $portalId
            || (string) $existing->path !== $path)) {
            throw new RuntimeException('V20-I05 Access Matrix PO menu conflicts with existing mapping.');
        }
        if (! $existing) {
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => $portalId,
                'code' => $code, 'name' => 'Purchase Order', 'path' => $path,
                'sort_order' => 40, 'permission_view' => $permissions[0],
                'permission_create' => null, 'permission_update' => $permissions[1],
                'permission_delete' => null, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        // Default deny: never grant I05 permissions to a role automatically.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Preserve purchasing documents, WhatsApp evidence, and audit links.
    }
};
