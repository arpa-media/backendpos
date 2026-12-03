<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const TABLE = 'finance_f03_hf03_pt_domain_journal_refs';

    public function up(): void
    {
        foreach (['finance_general_postings', 'finance_pt_journal_entries',
            'finance_pt_general_posting_links'] as $dependency) {
            if (!Schema::hasTable($dependency)) {
                throw new RuntimeException("F03-HF03 dependency missing: {$dependency}");
            }
        }
        if (!Schema::hasIndex('finance_pt_journal_entries', 'ptj_i03_entry_company_id_uq')) {
            throw new RuntimeException('F03-HF03 requires composite (company_code, id) PT journal unique key.');
        }
        if (Schema::hasTable(self::TABLE)) {
            foreach (['id','company_code','general_posting_id','posting_version','module','source_table',
                'source_row_id','journal_entry_id','journal_no','reversal_journal_id','source_fingerprint',
                'source_snapshot_sha256','status','posted_at','reversed_at'] as $column) {
                if (!Schema::hasColumn(self::TABLE, $column)) {
                    throw new RuntimeException("F03-HF03 schema drift: {$column}");
                }
            }
            foreach (['f03hf03_gp_version_module_uq','f03hf03_domain_source_idx','f03hf03_pt_journal_idx'] as $index) {
                if (!Schema::hasIndex(self::TABLE, $index)) {
                    throw new RuntimeException("F03-HF03 index drift: {$index}");
                }
            }
            return;
        }

        // New PT-only typed reference table. NO changes to any legacy FK or domain row.
        // A future cutover may insert here only in the same GP/PT-journal transaction.
        Schema::create(self::TABLE, function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('company_code', 16);
            $t->char('general_posting_id', 26);
            $t->unsignedInteger('posting_version');
            $t->char('module', 3); // I11 ... I18
            $t->string('source_table', 80);
            $t->char('source_row_id', 26);
            $t->char('journal_entry_id', 26);
            $t->string('journal_no', 48);
            $t->char('reversal_journal_id', 26)->nullable();
            $t->string('status', 16)->default('POSTED');
            $t->char('source_fingerprint', 64);
            $t->char('source_snapshot_sha256', 64);
            $t->timestamp('posted_at');
            $t->timestamp('reversed_at')->nullable();
            $t->timestamps();

            $t->unique(['general_posting_id','posting_version','module'], 'f03hf03_gp_version_module_uq');
            $t->index(['company_code','source_table','source_row_id'], 'f03hf03_domain_source_idx');
            $t->index(['company_code','journal_entry_id'], 'f03hf03_pt_journal_idx');
            $t->foreign('general_posting_id', 'f03hf03_gp_fk')
                ->references('id')->on('finance_general_postings')->restrictOnDelete();
            $t->foreign(['company_code','journal_entry_id'], 'f03hf03_pt_domain_ref_fk')
                ->references(['company_code','id'])->on('finance_pt_journal_entries')->restrictOnDelete();
            $t->foreign(['company_code','reversal_journal_id'], 'f03hf03_pt_reverse_ref_fk')
                ->references(['company_code','id'])->on('finance_pt_journal_entries')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Accounting lineage may be referenced later. Do not automatically drop it.
        throw new RuntimeException('F03-HF03 is forward-only. Domain journal lineage requires audited retirement.');
    }
};
