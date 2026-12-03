<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_v11_company_coas','finance_v11_i10_coa_gl_bridges','finance_general_postings',
            'fnb_os_purchase_orders','fnb_os_goods_receipts','fnb_os_gr_batches',
            'fnb_os_po_invoices','fnb_os_po_finance_outbox','fnb_os_gr_finance_outbox',
            'fnb_os_finance_payments','stk_goods_receipts','stk_inventory_movements'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('ERP V11 I16 memerlukan tabel '.$table.'; jalankan migrasi existing/I08–I15 dahulu.');
        }
        if (!Schema::hasTable('finance_v11_i16_maps')) {
            Schema::create('finance_v11_i16_maps', function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->string('mapping_key',64)->unique('i16_map_key_uq');
                $t->string('company_code',12); $t->string('outlet_id',36);
                $t->string('role',32); $t->string('treasury_key',80)->default('');
                $t->string('v11_coa_id',36); $t->boolean('is_active')->default(true);
                $t->string('updated_by_user_id',36)->nullable(); $t->timestamps();
                $t->index(['company_code','outlet_id','role'],'i16_map_scope_idx');
            });
        }
        if (!Schema::hasTable('finance_v11_i16_events')) {
            Schema::create('finance_v11_i16_events', function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->string('stage',28); $t->string('reference_id',80);
                $t->string('po_id',36); $t->string('gr_id',36)->nullable();
                $t->string('company_code',12); $t->string('outlet_id',36);
                $t->string('status',22)->default('DRAFT');
                $t->decimal('amount',20,2); $t->decimal('inventory_amount',20,2)->nullable();
                $t->decimal('variance_amount',20,2)->nullable(); $t->decimal('input_tax_amount',20,2)->nullable(); $t->date('business_date');
                $t->string('source_fingerprint',64); $t->json('source_snapshot');
                $t->string('general_posting_id',36)->nullable()->unique('i16_gp_uq');
                $t->string('posted_journal_id',36)->nullable(); $t->string('reversal_journal_id',36)->nullable();
                $t->string('proof_storage_path',512)->nullable(); $t->string('proof_sha256',64)->nullable();
                $t->text('review_reason'); $t->string('created_by_user_id',36)->nullable(); $t->timestamps();
                $t->unique(['stage','reference_id'],'i16_event_source_uq');
                $t->index(['po_id','stage','status'],'i16_po_stage_idx');
                $t->index(['company_code','outlet_id','business_date'],'i16_scope_date_idx');
            });
        }
    }
    public function down():void
    {
        // Audit and accounting evidence must never be silently dropped.
        if (Schema::hasTable('finance_v11_i16_events') || Schema::hasTable('finance_v11_i16_maps')) {
            throw new RuntimeException('ERP V11 I16 requires an audited manual rollback; historical journal evidence is retained.');
        }
    }
};
