<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The old finance_chart_of_accounts (globally unique code) and its journal FKs
        // remain untouched until the I09/I10 controlled ledger cutover.
        if (! Schema::hasTable('finance_companies')) {
            throw new RuntimeException('I08 requires the existing finance_companies table; apply the Finance foundation first.');
        }

        if (! Schema::hasTable('finance_v11_coa_import_batches')) {
            Schema::create('finance_v11_coa_import_batches', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('company_code', 16)->index();
                $table->char('workbook_sha256', 64);
                $table->char('resolution_sha256', 64)->nullable();
                $table->string('name_policy', 32);
                $table->string('operator', 120);
                $table->unsignedInteger('account_count');
                $table->string('status', 20)->default('COMMITTED');
                $table->timestamps();
                $table->index(['company_code', 'created_at'], 'v11i08_batch_company_date_idx');
            });
        }

        if (! Schema::hasTable('finance_v11_company_coas')) {
            Schema::create('finance_v11_company_coas', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('company_code', 16);
                $table->string('code', 32);
                $table->string('name', 180);
                $table->string('account_type', 40);
                $table->string('normal_balance', 12)->nullable();
                $table->char('parent_account_id', 26)->nullable()->index();
                $table->unsignedTinyInteger('level_no')->default(1);
                $table->boolean('is_header')->default(false);
                $table->boolean('is_postable')->default(false);
                $table->boolean('is_active')->default(true);
                $table->string('account_group', 120)->nullable();
                $table->string('sub_group', 120)->nullable();
                $table->string('cash_flow_category', 120)->nullable();
                $table->string('detail_account', 180)->nullable();
                $table->string('section', 120)->nullable();
                $table->unsignedInteger('source_row');
                $table->char('workbook_sha256', 64);
                $table->char('import_batch_id', 26);
                $table->timestamps();
                $table->unique(['company_code', 'code'], 'v11i08_company_code_unique');
                $table->unique(['company_code', 'source_row'], 'v11i08_company_row_unique');
                $table->index(['company_code', 'account_type', 'is_active'], 'v11i08_company_type_active');
                $table->index(['company_code', 'is_postable'], 'v11i08_company_postable');
                $table->foreign('import_batch_id', 'v11i08_account_batch_fk')
                    ->references('id')->on('finance_v11_coa_import_batches')->restrictOnDelete();
            });
        }

        $now = now();
        foreach (['BKJB' => 'PT Bhineka Karya Jaya Bersama',
                  'MDMF' => 'PT Makanan dan Minuman Favoritmu',
                  'APB' => 'PT Aneka Produk Berkah'] as $code => $legal) {
            if (! DB::table('finance_companies')->where('code', $code)->exists()) {
                DB::table('finance_companies')->insert([
                    'code' => $code,
                    'name' => 'PT '.$code,
                    'legal_name' => $legal,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Do not drop an imported CoA even during a manual rollback.
        foreach (['finance_v11_company_coas', 'finance_v11_coa_import_batches'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('I08 rollback blocked: imported CoA exists. Preserve master data and use a forward migration.');
            }
        }
        Schema::dropIfExists('finance_v11_company_coas');
        Schema::dropIfExists('finance_v11_coa_import_batches');
        // Deliberately preserve finance_companies, including any new APB record.
    }
};
