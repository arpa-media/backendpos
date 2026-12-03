<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_purchase_orders', 'fnb_os_purchase_order_items', 'fnb_os_po_message_events',
            'fnb_os_po_execution_events', 'fnb_os_suppliers'] as $name) {
            if (! Schema::hasTable($name)) {
                throw new RuntimeException("Penggantian supplier PO memerlukan tabel {$name}.");
            }
        }
        if (Schema::hasTable('fnb_os_po_supplier_changes')) return;
        Schema::create('fnb_os_po_supplier_changes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('po_id');
            $table->string('outlet_id', 36);
            $table->string('client_change_key', 64);
            $table->string('old_supplier_id', 36);
            $table->string('new_supplier_id', 36);
            $table->text('reason');
            $table->json('before_snapshot');
            $table->json('after_snapshot');
            $table->string('actor_user_id', 36)->nullable();
            $table->unsignedInteger('old_lock_version');
            $table->unsignedInteger('new_lock_version');
            $table->timestamps();
            $table->unique(['po_id', 'client_change_key'], 'fnb_po_sup_change_retry_uq');
            $table->index(['po_id', 'created_at'], 'fnb_po_sup_change_hist_idx');
            $table->foreign('po_id', 'fnb_po_sup_change_po_fk')
                ->references('id')->on('fnb_os_purchase_orders')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Non-destructive: keep approval and supplier-change audit history.
    }
};
