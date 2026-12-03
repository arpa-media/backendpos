<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_pd_v2_policy_b_maps', 'finance_v11_company_coas', 'users'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I12-I13 prerequisite missing: '.$table);
        }
        if (!Schema::hasTable('erp_ra_i12_i13_template_audits')) {
            Schema::create('erp_ra_i12_i13_template_audits', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('mapping_key', 64);
                $t->string('company_code', 16);
                $t->string('category_code', 40);
                $t->string('role', 32);
                $t->string('treasury_account_id', 80)->default('');
                $t->char('previous_coa_id', 26)->nullable();
                $t->char('new_coa_id', 26);
                $t->unsignedInteger('revision');
                $t->char('actor_user_id', 26);
                $t->string('action', 24);
                $t->timestamp('created_at');
                $t->index(['mapping_key', 'revision'], 'ra1213_tmpl_rev');
            });
        }
        if (!Schema::hasTable('erp_ra_i12_i13_coa_name_audits')) {
            Schema::create('erp_ra_i12_i13_coa_name_audits', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16);
                $t->char('company_coa_id', 26);
                $t->string('previous_name', 180);
                $t->string('new_name', 180);
                $t->char('actor_user_id', 26);
                $t->timestamp('created_at');
                $t->index(['company_code', 'company_coa_id'], 'ra1213_coa_pt');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('I12-I13 audit evidence must remain; code rollback never drops audit history.');
    }
};
