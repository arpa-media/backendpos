<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_reconciliations', 'finance_general_postings',
            'finance_v11_coa_mappings', 'finance_v11_i10_coa_gl_bridges'] as $name) {
            if (! Schema::hasTable($name)) throw new RuntimeException("I11 requires {$name} from I08–I10.");
        }
        if (! Schema::hasTable('finance_v11_i11_sales_recon_links')) {
            Schema::create('finance_v11_i11_sales_recon_links', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('reconciliation_id', 26);
                $t->char('general_posting_id', 26)->unique('v11i11_gp_unique');
                $t->string('marking', 16);
                $t->char('source_fingerprint', 64);
                $t->char('source_revision', 64);
                $t->unsignedInteger('reconciliation_version')->default(0);
                $t->char('posted_journal_id', 26)->nullable();
                $t->string('posted_journal_no', 64)->nullable();
                $t->char('created_by_user_id', 26)->nullable();
                $t->timestamps();
                $t->unique(['reconciliation_id', 'marking'], 'v11i11_rec_marking_unique');
                $t->index(['reconciliation_id', 'reconciliation_version'], 'v11i11_rec_version_idx');
                $t->foreign('reconciliation_id', 'v11i11_rec_fk')->references('id')->on('finance_reconciliations')->restrictOnDelete();
                $t->foreign('general_posting_id', 'v11i11_gp_fk')->references('id')->on('finance_general_postings')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('finance_v11_i11_sales_recon_links')) return;
        if (DB::table('finance_v11_i11_sales_recon_links')->exists()) {
            throw new RuntimeException('I11 linkage contains accounting audit data. Rollback blocked; use forward migration.');
        }
        Schema::dropIfExists('finance_v11_i11_sales_recon_links');
    }
};
