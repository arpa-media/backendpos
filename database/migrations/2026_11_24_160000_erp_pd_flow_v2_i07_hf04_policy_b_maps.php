<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_v11_company_coas', 'finance_v11_i10_coa_gl_bridges',
            'finance_treasury_accounts', 'pur_v2_requests', 'users'] as $required) {
            if (!Schema::hasTable($required)) throw new RuntimeException("I07-HF04 prerequisite missing: {$required}");
        }
        if (!Schema::hasTable('finance_pd_v2_policy_b_maps')) {
            Schema::create('finance_pd_v2_policy_b_maps', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('mapping_key', 64)->unique();
                $t->string('company_code', 16);
                $t->char('outlet_id', 26)->nullable();
                $t->string('category_code', 40)->default('');
                $t->string('role', 32);
                $t->string('treasury_account_id', 80)->default('');
                $t->char('v11_coa_id', 26);
                $t->unsignedInteger('revision')->default(1);
                $t->boolean('is_active')->default(true);
                $t->char('updated_by_user_id', 26)->nullable();
                $t->timestamps();
                $t->index(['company_code', 'outlet_id', 'role', 'category_code'], 'pdb04_maps_lookup');
            });
        }
        if (!Schema::hasTable('finance_pd_v2_policy_b_map_audits')) {
            Schema::create('finance_pd_v2_policy_b_map_audits', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('mapping_key', 64);
                $t->string('company_code', 16);
                $t->char('request_id', 26);
                $t->char('previous_coa_id', 26)->nullable();
                $t->char('new_coa_id', 26);
                $t->unsignedInteger('revision');
                $t->char('actor_user_id', 26);
                $t->string('action', 24);
                $t->timestamp('created_at');
                $t->index(['company_code', 'request_id'], 'pdb04_audits_request');
                $t->index(['mapping_key', 'revision'], 'pdb04_audits_mapping');
            });
        }
    }

    public function down(): void
    {
        foreach (['finance_pd_v2_policy_b_map_audits', 'finance_pd_v2_policy_b_maps'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('I07-HF04 CoA mapping audit exists; do not destroy accounting history.');
            }
        }
        Schema::dropIfExists('finance_pd_v2_policy_b_map_audits');
        Schema::dropIfExists('finance_pd_v2_policy_b_maps');
    }
};
