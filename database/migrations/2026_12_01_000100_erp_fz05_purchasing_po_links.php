<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['stk_requests', 'pur_purchase_orders', 'pur_fund_requests',
            'fnb_os_requests', 'fnb_os_purchase_orders', 'finance_general_postings'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('FZ05 prerequisite missing: '.$table);
            }
        }
        if (Schema::hasTable('finance_fz05_purchasing_po_links')) return;

        Schema::create('finance_fz05_purchasing_po_links', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('source_type', 30);
            $t->string('request_id', 36);
            $t->string('po_id', 36);
            $t->string('company_code', 16)->nullable();
            $t->string('outlet_id', 36);
            $t->date('business_date')->nullable();
            $t->decimal('amount', 20, 2)->nullable();
            $t->string('status', 36);
            $t->string('reason_code', 72)->nullable();
            $t->char('source_fingerprint', 64);
            $t->char('mapping_fingerprint', 64)->nullable();
            $t->string('general_posting_id', 36)->nullable()->unique('fz05_gp_uq');
            $t->string('trigger_actor_id', 36)->nullable();
            $t->timestamps();
            $t->unique(['source_type', 'po_id'], 'fz05_source_po_uq');
            $t->index(['request_id', 'source_type'], 'fz05_request_source_idx');
            $t->index(['company_code', 'status'], 'fz05_company_status_idx');
        });
    }

    public function down(): void
    {
        // Immutable Finance source lineage cannot be erased automatically after a GP exists.
        if (Schema::hasTable('finance_fz05_purchasing_po_links')) {
            throw new RuntimeException('FZ05 rollback requires audited manual reconciliation; no automatic delete.');
        }
    }
};
