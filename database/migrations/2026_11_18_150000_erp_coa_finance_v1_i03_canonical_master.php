<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only shadow master. Existing V11/legacy CoA and every posting FK stay
 * intact until a separately approved cutover after live reconciliation.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['finance_companies', 'finance_v11_company_coas', 'finance_chart_of_accounts'] as $required) {
            if (! Schema::hasTable($required)) {
                throw new RuntimeException('I03 requires baseline table '.$required.'; no canonical DDL was applied.');
            }
        }
        if (! Schema::hasTable('finance_v1_i03_import_batches')) {
            Schema::create('finance_v1_i03_import_batches', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('company_code', 16)->index();
                $table->char('workbook_sha256', 64);
                $table->string('name_policy', 24);
                $table->string('operator', 120);
                $table->string('backup_reference', 120);
                $table->string('restore_reference', 120);
                $table->string('live_probe_reference', 120);
                $table->unsignedInteger('account_count');
                $table->string('status', 24);
                $table->timestamps();
                $table->index(['company_code', 'created_at'], 'coafinv1i03_batch_company_date');
            });
        }
        if (! Schema::hasTable('finance_v1_i03_company_coas')) {
            Schema::create('finance_v1_i03_company_coas', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('company_code', 16);
                $table->string('code', 32);
                $table->string('name', 180);
                $table->string('account_type', 40);
                $table->string('normal_balance', 12)->nullable();
                $table->char('parent_account_id', 26)->nullable()->index();
                $table->unsignedTinyInteger('level_no');
                $table->boolean('is_header');
                $table->boolean('is_postable');
                $table->boolean('is_active');
                $table->string('account_group', 120)->nullable();
                $table->string('sub_group', 120)->nullable();
                $table->string('cash_flow_category', 120)->nullable();
                $table->string('detail_account', 180)->nullable();
                $table->string('section', 120)->nullable();
                $table->string('subsection', 120)->nullable();
                $table->unsignedInteger('source_row');
                $table->string('name_policy', 24);
                $table->char('workbook_sha256', 64);
                $table->char('import_batch_id', 26);
                $table->timestamps();
                $table->unique(['company_code', 'code'], 'coafinv1i03_company_code_uq');
                $table->unique(['company_code', 'source_row'], 'coafinv1i03_company_source_row_uq');
                $table->index(['company_code', 'is_postable', 'is_active'], 'coafinv1i03_postable_active');
                $table->index(['company_code', 'account_type'], 'coafinv1i03_type');
                $table->foreign('parent_account_id', 'coafinv1i03_parent_fk')
                    ->references('id')->on('finance_v1_i03_company_coas')->restrictOnDelete();
                $table->foreign('import_batch_id', 'coafinv1i03_batch_fk')
                    ->references('id')->on('finance_v1_i03_import_batches')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        // Finance evidence is append-only; deleting a master in migrate:rollback
        // is unsafe even when it has no current posting integration.
        throw new RuntimeException('I03 canonical tables are forward-only. Do not delete Finance master or batches.');
    }
};
