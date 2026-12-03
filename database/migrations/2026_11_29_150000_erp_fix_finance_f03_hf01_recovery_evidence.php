<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Recovery attestations for the five pre-F03 native DRAFTs; zero backfill in migration. */
return new class extends Migration {
    private const TABLE = 'finance_f03_hf01_draft_recoveries';

    public function up(): void
    {
        foreach (['finance_general_postings', 'finance_f03_gp_v11_draft_lines',
                  'finance_v11_company_coas', 'finance_pt_general_posting_links'] as $name) {
            if (!Schema::hasTable($name)) {
                throw new RuntimeException("F03-HF01 SAFE_STOP: prerequisite {$name} missing.");
            }
        }
        if (Schema::hasTable(self::TABLE)) {
            throw new RuntimeException('F03-HF01 SAFE_STOP: recovery table already exists; inspect before retry.');
        }
        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->char('general_posting_id', 26)->unique('fin_f03hf01_gp_uq');
            $table->string('company_code', 16);
            $table->unsignedInteger('line_count');
            $table->char('snapshot_sha256', 64);
            $table->char('original_metadata_sha256', 64);
            $table->char('original_source_fingerprint', 64);
            $table->char('recovery_plan_sha256', 64);
            $table->string('recovery_basis', 64);
            $table->timestamp('recovered_at');
            $table->timestamps();
            // Consistent with F03 DRAFT-only lines: a zero-version GP may be
            // removed by the existing permitted draft-delete workflow.
            $table->foreign('general_posting_id', 'fin_f03hf01_gp_fk')
                ->references('id')->on('finance_general_postings')->cascadeOnDelete();
            $table->index(['company_code', 'recovered_at'], 'fin_f03hf01_company_date_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('F03-HF01 recovery evidence is forward-only; rollback must not erase provenance.');
    }
};
