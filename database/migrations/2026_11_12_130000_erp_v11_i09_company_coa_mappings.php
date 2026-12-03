<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_v11_company_coas', 'finance_companies', 'outlets', 'payment_methods', 'users', 'finance_outlet_company_mappings'] as $required) {
            if (! Schema::hasTable($required)) {
                throw new RuntimeException("ERP V11 I09 requires {$required}. Run I08 and existing Finance migrations first.");
            }
        }
        if (! Schema::hasTable('finance_v11_outlet_aliases')) {
            Schema::create('finance_v11_outlet_aliases', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16);
                $t->char('outlet_id', 26);
                $t->string('company_outlet_code', 12);
                $t->string('outlet_short_code', 20);
                $t->char('updated_by_user_id', 26)->nullable();
                $t->timestamps();
                $t->unique(['company_code', 'company_outlet_code'], 'v11i09_alias_company_outcode_uq');
                $t->unique('outlet_id', 'v11i09_alias_outlet_uq');
                $t->index(['company_code', 'outlet_id'], 'v11i09_alias_company_outlet_idx');
                $t->foreign('company_code', 'v11i09_alias_company_fk')->references('code')->on('finance_companies')->restrictOnDelete();
                $t->foreign('outlet_id', 'v11i09_alias_outlet_fk')->references('id')->on('outlets')->restrictOnDelete();
            });
        }
        if (! Schema::hasTable('finance_v11_coa_mappings')) {
            Schema::create('finance_v11_coa_mappings', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('mapping_key', 64)->unique();
                $t->string('company_code', 16)->index();
                $t->char('outlet_id', 26)->nullable()->index();
                $t->char('payment_method_id', 26)->nullable()->index();
                $t->string('mapping_type', 40);
                $t->char('coa_id', 26);
                $t->boolean('is_active')->default(true);
                $t->text('notes')->nullable();
                $t->char('updated_by_user_id', 26)->nullable();
                $t->timestamps();
                $t->index(['company_code', 'mapping_type', 'is_active'], 'v11i09_map_company_type_idx');
                $t->index(['company_code', 'outlet_id', 'payment_method_id'], 'v11i09_map_scope_idx');
                $t->foreign('coa_id', 'v11i09_map_coa_fk')->references('id')->on('finance_v11_company_coas')->restrictOnDelete();
                $t->foreign('company_code', 'v11i09_map_company_fk')->references('code')->on('finance_companies')->restrictOnDelete();
                $t->foreign('outlet_id', 'v11i09_map_outlet_fk')->references('id')->on('outlets')->restrictOnDelete();
                $t->foreign('payment_method_id', 'v11i09_map_payment_fk')->references('id')->on('payment_methods')->restrictOnDelete();
            });
        }
        if (! Schema::hasTable('finance_v11_coa_mapping_audits')) {
            Schema::create('finance_v11_coa_mapping_audits', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('mapping_id', 26);
                $t->string('action', 20);
                $t->json('before_value')->nullable();
                $t->json('after_value');
                $t->char('actor_user_id', 26)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['mapping_id', 'created_at'], 'v11i09_map_audit_ref_idx');
                $t->foreign('mapping_id', 'v11i09_audit_map_fk')->references('id')->on('finance_v11_coa_mappings')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        // Production-safe: never silently drop company mappings / audit evidence.
        foreach (['finance_v11_coa_mappings', 'finance_v11_outlet_aliases', 'finance_v11_coa_mapping_audits'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('I09 rollback blocked: mapping/audit data exists. Preserve data; use forward migration.');
            }
        }
        Schema::dropIfExists('finance_v11_coa_mapping_audits');
        Schema::dropIfExists('finance_v11_coa_mappings');
        Schema::dropIfExists('finance_v11_outlet_aliases');
    }
};
