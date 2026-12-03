<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_pd_v2_policy_b_maps', 'finance_v11_company_coas',
            'finance_outlet_company_mappings', 'outlets', 'payment_methods', 'users'] as $required) {
            if (!Schema::hasTable($required)) throw new RuntimeException('R03 prerequisite missing: '.$required);
        }
        if (!Schema::hasColumn('finance_pd_v2_policy_b_maps', 'payment_method_id')) {
            Schema::table('finance_pd_v2_policy_b_maps', static function (Blueprint $t): void {
                // Existing R01/R02 PT templates remain unchanged; NULL means default.
                $t->char('payment_method_id', 26)->nullable()->after('treasury_account_id');
                $t->index(['company_code', 'outlet_id', 'payment_method_id'], 'ra1213r03_map_scope_idx');
            });
        }
        if (!Schema::hasTable('erp_ra_i12_i13_r03_scope_audits')) {
            Schema::create('erp_ra_i12_i13_r03_scope_audits', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('mapping_key', 64);
                $t->string('company_code', 16);
                $t->string('process_code', 40);
                $t->string('category_code', 40)->default('');
                $t->string('role', 32);
                $t->char('outlet_id', 26)->nullable();
                $t->char('payment_method_id', 26)->nullable();
                $t->string('treasury_account_id', 80)->default('');
                $t->char('previous_coa_id', 26)->nullable();
                $t->char('new_coa_id', 26);
                $t->unsignedInteger('revision');
                $t->char('actor_user_id', 26);
                $t->string('action', 24);
                $t->timestamp('created_at');
                $t->index(['mapping_key', 'revision'], 'ra1213r03_audit_rev_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('R03 scope/history is additive and must not be deleted by a code rollback.');
    }
};
