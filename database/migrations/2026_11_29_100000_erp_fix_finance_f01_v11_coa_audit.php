<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('finance_v11_company_coas') || !Schema::hasTable('users')) {
            throw new RuntimeException('F01 prerequisite missing: finance_v11_company_coas / users.');
        }
        if (!Schema::hasTable('finance_f01_v11_coa_edit_audits')) {
            Schema::create('finance_f01_v11_coa_edit_audits', static function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('company_code', 16);
                $table->char('company_coa_id', 26);
                $table->string('old_code', 32);
                $table->string('new_code', 32);
                $table->string('old_name', 180);
                $table->string('new_name', 180);
                $table->string('old_account_type', 40);
                $table->string('new_account_type', 40);
                $table->string('old_normal_balance', 12)->nullable();
                $table->string('new_normal_balance', 12)->nullable();
                $table->string('changed_fields', 120);
                $table->char('actor_user_id', 26);
                $table->timestamp('created_at');
                $table->index(['company_code', 'company_coa_id'], 'finance_f01_coa_pt_history');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Histori audit perubahan CoA harus dipertahankan. Rollback kode tidak boleh menghapus audit.');
    }
};
