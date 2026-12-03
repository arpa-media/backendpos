<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Canonical I05 shadow mapping only; never modifies legacy CoA or journal FKs. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['finance_companies', 'outlets', 'payment_methods', 'outlet_payment_method',
            'finance_outlet_company_mappings', 'finance_v1_i03_company_coas', 'users'] as $required) {
            if (! Schema::hasTable($required)) {
                throw new RuntimeException("I05 requires {$required}; install I03 and Finance foundations first.");
            }
        }
        if (! Schema::hasTable('finance_v1_i05_outlet_aliases')) {
            Schema::create('finance_v1_i05_outlet_aliases', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16);
                $t->char('outlet_id', 26);
                $t->string('company_outlet_code', 12);
                $t->string('outlet_short_code', 20);
                $t->boolean('is_active')->default(true);
                $t->char('updated_by_user_id', 26)->nullable();
                $t->timestamps();
                $t->unique('outlet_id', 'coafinv1i05_alias_outlet_uq');
                $t->unique(['company_code', 'company_outlet_code'], 'coafinv1i05_alias_code_uq');
                $t->unique(['company_code', 'outlet_short_code'], 'coafinv1i05_alias_short_uq');
                $t->foreign('company_code', 'coafinv1i05_alias_company_fk')->references('code')->on('finance_companies')->restrictOnDelete();
                $t->foreign('outlet_id', 'coafinv1i05_alias_outlet_fk')->references('id')->on('outlets')->restrictOnDelete();
            });
        }
        if (! Schema::hasTable('finance_v1_i05_payment_coa_mappings')) {
            Schema::create('finance_v1_i05_payment_coa_mappings', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('mapping_key', 64)->unique();
                $t->string('company_code', 16);
                $t->char('outlet_id', 26);
                $t->char('payment_method_id', 26);
                $t->string('mapping_role', 40);
                $t->char('canonical_coa_id', 26);
                $t->boolean('is_active')->default(true);
                $t->string('notes', 500)->nullable();
                $t->char('updated_by_user_id', 26)->nullable();
                $t->timestamps();
                $t->index(['company_code', 'outlet_id', 'is_active'], 'coafinv1i05_company_outlet_idx');
                $t->index(['outlet_id', 'payment_method_id'], 'coafinv1i05_outlet_payment_idx');
                $t->foreign('company_code', 'coafinv1i05_map_company_fk')->references('code')->on('finance_companies')->restrictOnDelete();
                $t->foreign('outlet_id', 'coafinv1i05_map_outlet_fk')->references('id')->on('outlets')->restrictOnDelete();
                $t->foreign('payment_method_id', 'coafinv1i05_map_payment_fk')->references('id')->on('payment_methods')->restrictOnDelete();
                $t->foreign('canonical_coa_id', 'coafinv1i05_map_coa_fk')->references('id')->on('finance_v1_i03_company_coas')->restrictOnDelete();
            });
        }
        if (! Schema::hasTable('finance_v1_i05_mapping_audits')) {
            Schema::create('finance_v1_i05_mapping_audits', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('entity', 20);
                $t->char('entity_id', 26);
                $t->string('action', 20);
                $t->json('before_value')->nullable();
                $t->json('after_value');
                $t->char('actor_user_id', 26)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['entity', 'entity_id', 'created_at'], 'coafinv1i05_audit_lookup_idx');
            });
        }
    }

    public function down(): void
    {
        // Deliberately forward-only: aliases and approved account assignments are Finance evidence.
        throw new RuntimeException('I05 is forward-only. Preserve canonical mappings and audit trail; rollback copied code only.');
    }
};
