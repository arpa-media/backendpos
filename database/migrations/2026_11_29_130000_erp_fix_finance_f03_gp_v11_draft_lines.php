<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F03 additive draft-only lineage. NOT a GP -> PT ledger writer cutover.
 * Rows are frozen before GP DRAFT commit; GL never consumes this table.
 */
return new class extends Migration {
    private const TABLE = 'finance_f03_gp_v11_draft_lines';

    public function up(): void
    {
        foreach (['finance_general_postings', 'finance_v11_company_coas', 'finance_pt_journal_entries', 'finance_pt_journal_lines'] as $required) {
            if (!Schema::hasTable($required)) {
                throw new RuntimeException("F03 SAFE_STOP: required prerequisite table {$required} is absent.");
            }
        }
        if (!Schema::hasIndex('finance_v11_company_coas', 'ptj_i03_company_coa_pair_uq')) {
            throw new RuntimeException('F03 SAFE_STOP: composite PT/CoA unique index from PT journal foundation is missing.');
        }
        if (Schema::hasTable(self::TABLE)) {
            throw new RuntimeException('F03 SAFE_STOP: draft snapshot table already exists outside this migration. Review before retry.');
        }
        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->char('general_posting_id', 26);
            $table->unsignedInteger('posting_version')->default(0);
            $table->unsignedInteger('line_no');
            $table->string('company_code', 16);
            $table->char('company_coa_id', 26);
            $table->string('account_code', 32);
            $table->string('account_name', 180);
            $table->string('account_type', 40);
            $table->string('normal_balance', 12);
            $table->decimal('debit', 18, 2);
            $table->decimal('credit', 18, 2);
            $table->text('description')->nullable();
            $table->date('business_date');
            $table->date('journal_date');
            $table->string('source_key', 150);
            $table->string('source_identity', 191);
            $table->char('source_fingerprint', 64);
            $table->char('snapshot_sha256', 64);
            $table->char('line_sha256', 64);
            $table->timestamps();

            $table->unique(['general_posting_id', 'line_no'], 'fin_f03_gp_line_uq');
            $table->index(['company_code', 'business_date'], 'fin_f03_company_date_idx');
            $table->index(['company_code', 'company_coa_id'], 'fin_f03_company_coa_idx');
            // Never deletes an active posted GL journal. Only GP DRAFT with
            // zero historical postings may be physically deleted by the app.
            $table->foreign('general_posting_id', 'fin_f03_gp_fk')
                ->references('id')->on('finance_general_postings')->cascadeOnDelete();
            $table->foreign(['company_code', 'company_coa_id'], 'fin_f03_coa_pt_fk')
                ->references(['company_code', 'id'])->on('finance_v11_company_coas')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('F03 line provenance is forward-only; do not rollback or erase audit snapshots.');
    }
};
