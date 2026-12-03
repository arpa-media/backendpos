<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I06 crosswalk review ledger: deliberately not a journal writer.
 * finance_journal_entry_lines.account_id still references legacy chart_of_accounts.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['finance_companies', 'finance_v1_i03_company_coas', 'finance_v1_i05_outlet_aliases',
            'finance_chart_of_accounts', 'finance_v11_company_coas', 'finance_general_postings',
            'finance_journal_entries', 'finance_journal_entry_lines', 'users'] as $required) {
            if (! Schema::hasTable($required)) {
                throw new RuntimeException('I06 prerequisite missing: '.$required);
            }
        }
        if (! Schema::hasTable('finance_v1_i06_canonical_gl_crosswalks')) {
            Schema::create('finance_v1_i06_canonical_gl_crosswalks', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16);
                $t->char('canonical_coa_id', 26);
                $t->char('legacy_coa_id', 26);
                $t->char('v11_coa_id', 26)->nullable();
                $t->string('status', 24)->default('PROPOSED');
                $t->boolean('is_active')->default(false);
                $t->boolean('code_mismatch')->default(false);
                $t->string('review_note', 500);
                $t->char('updated_by_user_id', 26)->nullable();
                $t->timestamps();
                $t->unique(['company_code', 'canonical_coa_id'], 'coafinv1i06_company_canonical_uq');
                $t->unique(['company_code', 'legacy_coa_id'], 'coafinv1i06_company_legacy_uq');
                $t->index(['company_code', 'status', 'is_active'], 'coafinv1i06_status_idx');
                $t->foreign('company_code', 'coafinv1i06_company_fk')->references('code')->on('finance_companies')->restrictOnDelete();
                $t->foreign('canonical_coa_id', 'coafinv1i06_canonical_fk')->references('id')->on('finance_v1_i03_company_coas')->restrictOnDelete();
                $t->foreign('legacy_coa_id', 'coafinv1i06_legacy_fk')->references('id')->on('finance_chart_of_accounts')->restrictOnDelete();
                $t->foreign('v11_coa_id', 'coafinv1i06_v11_fk')->references('id')->on('finance_v11_company_coas')->restrictOnDelete();
            });
        }
        if (! Schema::hasTable('finance_v1_i06_crosswalk_audits')) {
            Schema::create('finance_v1_i06_crosswalk_audits', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('crosswalk_id', 26);
                $t->string('action', 20);
                $t->json('before_value')->nullable();
                $t->json('after_value');
                $t->char('actor_user_id', 26)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['crosswalk_id', 'created_at'], 'coafinv1i06_audit_idx');
                $t->foreign('crosswalk_id', 'coafinv1i06_audit_fk')->references('id')->on('finance_v1_i06_canonical_gl_crosswalks')->restrictOnDelete();
            });
        }
        if (! Schema::hasTable('finance_v1_i06_period_controls')) {
            Schema::create('finance_v1_i06_period_controls', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16);
                $t->char('period_ym', 7); // YYYY-MM of business date, not server time
                $t->boolean('is_locked')->default(true);
                $t->string('approval_reference', 180)->nullable();
                $t->char('updated_by_user_id', 26)->nullable();
                $t->timestamps();
                $t->unique(['company_code', 'period_ym'], 'coafinv1i06_period_uq');
                $t->foreign('company_code', 'coafinv1i06_period_company_fk')->references('code')->on('finance_companies')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('I06 Finance crosswalk/period evidence is forward-only; never drop audit data.');
    }
};
