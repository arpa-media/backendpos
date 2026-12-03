<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_v11_company_coas','finance_v11_coa_mappings','finance_general_postings','finance_general_posting_journals','finance_chart_of_accounts','finance_companies'] as $required) {
            if (!Schema::hasTable($required)) throw new RuntimeException("ERP V11 I10 requires {$required}; apply I08 and I09 first.");
        }
        if (!Schema::hasTable('finance_v11_i10_coa_gl_bridges')) {
            Schema::create('finance_v11_i10_coa_gl_bridges', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code',16);
                $t->char('v11_coa_id',26);
                $t->char('legacy_coa_id',26);
                $t->boolean('is_active')->default(true);
                $t->string('approval_reason',500);
                $t->char('approved_by_user_id',26)->nullable();
                $t->timestamps();
                $t->unique(['company_code','v11_coa_id'],'v11i10_bridge_v11_uq');
                $t->unique(['company_code','legacy_coa_id'],'v11i10_bridge_legacy_uq');
                $t->index(['company_code','is_active'],'v11i10_bridge_scope_idx');
                $t->foreign('v11_coa_id','v11i10_bridge_v11_fk')->references('id')->on('finance_v11_company_coas')->restrictOnDelete();
                $t->foreign('legacy_coa_id','v11i10_bridge_old_fk')->references('id')->on('finance_chart_of_accounts')->restrictOnDelete();
            });
        }
        if (!Schema::hasTable('finance_v11_i10_bridge_audits')) {
            Schema::create('finance_v11_i10_bridge_audits', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('bridge_id',26);
                $t->string('action',24);
                $t->json('before_value')->nullable();
                $t->json('after_value')->nullable();
                $t->char('actor_user_id',26)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['bridge_id','created_at'],'v11i10_audit_bridge_idx');
                $t->foreign('bridge_id','v11i10_audit_bridge_fk')->references('id')->on('finance_v11_i10_coa_gl_bridges')->restrictOnDelete();
            });
        }
    }
    public function down(): void
    {
        foreach (['finance_v11_i10_bridge_audits','finance_v11_i10_coa_gl_bridges'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('I10 rollback blocked: approved mapping or audit records exist. Keep accounting crosswalk and use a forward migration.');
            }
        }
        Schema::dropIfExists('finance_v11_i10_bridge_audits');
        Schema::dropIfExists('finance_v11_i10_coa_gl_bridges');
    }
};
