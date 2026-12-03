<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_pt_journal_entries', 'finance_general_postings'] as $required) {
            if (!Schema::hasTable($required)) {
                throw new RuntimeException("Missing single-writer prerequisite: {$required}");
            }
        }
        if (!Schema::hasIndex('finance_pt_journal_entries', 'ptj_i03_entry_company_id_uq')) {
            throw new RuntimeException('Composite PT journal ownership constraint is missing.');
        }
        if (Schema::hasTable('finance_pt_general_posting_links')) {
            foreach (['id', 'company_code', 'general_posting_id', 'posting_version', 'journal_entry_id'] as $column) {
                if (!Schema::hasColumn('finance_pt_general_posting_links', $column)) {
                    throw new RuntimeException("PT GP link schema drift: {$column}");
                }
            }
            foreach (['ptgpl_i05_gp_version_uq', 'ptgpl_i05_pt_journal_uq'] as $index) {
                if (!Schema::hasIndex('finance_pt_general_posting_links', $index)) {
                    throw new RuntimeException("PT GP link index missing: {$index}");
                }
            }
            return;
        }

        // Empty PT-only link table. The existing GP->legacy-journal link and writer
        // are deliberately untouched. This table has no production consumer yet.
        Schema::create('finance_pt_general_posting_links', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('company_code', 16);
            $t->char('general_posting_id', 26);
            $t->unsignedInteger('posting_version');
            $t->char('journal_entry_id', 26);
            $t->string('source_key', 191);
            $t->char('source_snapshot_sha256', 64);
            $t->timestamp('committed_at')->nullable();
            $t->timestamps();

            $t->unique(['general_posting_id', 'posting_version'], 'ptgpl_i05_gp_version_uq');
            $t->unique(['company_code', 'journal_entry_id'], 'ptgpl_i05_pt_journal_uq');
            $t->unique(['company_code', 'source_key'], 'ptgpl_i05_source_key_uq');
            $t->index(['company_code', 'general_posting_id'], 'ptgpl_i05_pt_gp_idx');
            $t->foreign('general_posting_id', 'ptgpl_i05_gp_fk')
                ->references('id')->on('finance_general_postings')->restrictOnDelete();
            $t->foreign(['company_code', 'journal_entry_id'], 'ptgpl_i05_pt_entry_fk')
                ->references(['company_code', 'id'])->on('finance_pt_journal_entries')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // This is a forward-only finance foundation. Automatic rollback must
        // never drop potentially linked accounting evidence.
        throw new RuntimeException('PT GP link retirement requires a separate audited and approved migration.');
    }
};
