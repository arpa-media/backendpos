<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_fz05_purchasing_po_links', 'finance_general_postings',
            'finance_v11_i15_account_maps', 'finance_v11_i16_events', 'wh_v3_delivery_orders',
            'wh_v3_goods_receipts', 'wh_v3_outgoing_invoices', 'pur_invoices',
            'fnb_os_goods_receipts'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException('FZ06 prerequisite missing: '.$table);
        }
        if (Schema::hasTable('finance_fz06_lifecycle_links')) return;
        Schema::create('finance_fz06_lifecycle_links', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('source_type', 28);
            $t->string('stage', 48);
            $t->string('reference_id', 36);
            $t->string('request_id', 36)->nullable();
            $t->string('po_id', 36)->nullable();
            $t->string('company_code', 16)->nullable();
            $t->string('outlet_id', 36)->nullable();
            $t->decimal('amount', 20, 2)->nullable();
            $t->string('status', 36);
            $t->string('reason_code', 100)->nullable();
            $t->char('source_fingerprint', 64);
            $t->char('mapping_fingerprint', 64)->nullable();
            $t->string('general_posting_id', 36)->nullable()->unique('fz06_gp_uq');
            $t->string('treasury_transaction_id', 36)->nullable();
            $t->timestamps();
            $t->unique(['source_type', 'stage', 'reference_id'], 'fz06_source_stage_uq');
            $t->index(['request_id', 'source_type'], 'fz06_request_idx');
            $t->index(['po_id', 'source_type'], 'fz06_po_idx');
            $t->index(['status', 'created_at'], 'fz06_pending_idx');
        });
    }

    public function down(): void
    {
        // Source lineage is immutable. Never cascade-delete links to existing Finance drafts.
        if (Schema::hasTable('finance_fz06_lifecycle_links')) {
            throw new RuntimeException('FZ06 rollback requires audited manual reconciliation.');
        }
    }
};
