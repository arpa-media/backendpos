<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_pd_v2_policy_b_maps', 'finance_v11_company_coas', 'users'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('R02 master prerequisite missing: '.$table);
        }
        if (!Schema::hasTable('erp_ra_i12_i13_r02_template_audits')) {
            Schema::create('erp_ra_i12_i13_r02_template_audits', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('mapping_key', 64);
                $t->string('company_code', 16);
                $t->string('process_code', 40);
                $t->string('category_code', 40)->default('');
                $t->string('role', 32);
                $t->string('treasury_account_id', 80)->default('');
                $t->char('previous_coa_id', 26)->nullable();
                $t->char('new_coa_id', 26);
                $t->unsignedInteger('revision');
                $t->char('actor_user_id', 26);
                $t->string('action', 24);
                $t->timestamp('created_at');
                $t->index(['mapping_key', 'revision'], 'ra1213r02_mapping_revision');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('R02 mapping audit history must never be deleted by code rollback.');
    }
};
