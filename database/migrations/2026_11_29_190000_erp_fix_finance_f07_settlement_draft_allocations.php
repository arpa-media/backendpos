<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** F07: additive lineage for F06 DRAFT receivables. Legacy I12 tables are retained. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_v11_i12_settlements', 'finance_general_postings',
            'finance_reconciliation_payment_allocations', 'finance_v11_company_coas'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException("F07 membutuhkan {$table}.");
        }
        if (Schema::hasTable('finance_f07_settlement_draft_allocations')) return;
        Schema::create('finance_f07_settlement_draft_allocations', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->char('settlement_id', 26);
            $t->char('reconciliation_allocation_id', 26);
            $t->char('source_general_posting_id', 26);
            $t->char('receivable_coa_id', 26);
            $t->string('company_code', 16);
            $t->decimal('gross_amount', 18, 2);
            $t->string('source_fingerprint', 64);
            $t->string('source_snapshot_sha256', 64);
            $t->string('source_revision', 64);
            $t->timestamps();
            $t->unique(['settlement_id', 'reconciliation_allocation_id'], 'f07_settle_allocation_uq');
            $t->index('reconciliation_allocation_id', 'f07_alloc_source_idx');
            $t->index('source_general_posting_id', 'f07_alloc_gp_idx');
            $t->foreign('settlement_id', 'f07_alloc_batch_fk')
                ->references('id')->on('finance_v11_i12_settlements')->restrictOnDelete();
            $t->foreign('reconciliation_allocation_id', 'f07_alloc_recon_fk')
                ->references('id')->on('finance_reconciliation_payment_allocations')->restrictOnDelete();
            $t->foreign('source_general_posting_id', 'f07_alloc_gp_fk')
                ->references('id')->on('finance_general_postings')->restrictOnDelete();
            $t->foreign('receivable_coa_id', 'f07_alloc_coa_fk')
                ->references('id')->on('finance_v11_company_coas')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('F07 adalah migration forward-only; histori settlement tidak boleh dijatuhkan.');
    }
};
