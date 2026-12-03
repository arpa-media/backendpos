<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** FZ08: V11-only settlement preferences and immutable bank selection per staged batch. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_v11_company_coas', 'finance_v11_i12_settlements', 'payment_methods', 'outlets'] as $name) {
            if (!Schema::hasTable($name)) throw new RuntimeException("FZ08 requires {$name}.");
        }
        if (!Schema::hasTable('finance_fz08_settlement_rules')) {
            Schema::create('finance_fz08_settlement_rules', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16);
                $t->char('outlet_id', 26);
                $t->char('payment_method_id', 26);
                $t->string('marking', 16)->default('ALL');
                $t->char('bank_coa_id', 26);
                $t->unsignedTinyInteger('settlement_days')->default(1);
                $t->decimal('mdr_rate', 9, 5)->default(0);
                $t->decimal('mdr_fixed', 18, 2)->default(0);
                $t->decimal('admin_rate', 9, 5)->default(0);
                $t->decimal('admin_fixed', 18, 2)->default(0);
                $t->boolean('is_active')->default(true);
                $t->timestamps();
                $t->unique(['company_code','outlet_id','payment_method_id','marking'], 'fz08_rule_scope_uq');
                $t->index(['company_code','is_active'], 'fz08_rule_active_idx');
                $t->foreign('bank_coa_id','fz08_rule_bank_fk')->references('id')->on('finance_v11_company_coas')->restrictOnDelete();
            });
        }
        if (!Schema::hasTable('finance_fz08_settlement_bank_evidence')) {
            Schema::create('finance_fz08_settlement_bank_evidence', function (Blueprint $t): void {
                $t->char('settlement_id', 26)->primary();
                $t->char('bank_coa_id', 26);
                $t->char('rule_id', 26)->nullable();
                $t->date('eligible_from');
                $t->string('selection', 24);
                $t->decimal('mdr_rate', 9, 5)->default(0);
                $t->decimal('mdr_fixed', 18, 2)->default(0);
                $t->decimal('admin_rate', 9, 5)->default(0);
                $t->decimal('admin_fixed', 18, 2)->default(0);
                $t->timestamps();
                $t->foreign('settlement_id','fz08_evidence_batch_fk')->references('id')->on('finance_v11_i12_settlements')->restrictOnDelete();
                $t->foreign('bank_coa_id','fz08_evidence_bank_fk')->references('id')->on('finance_v11_company_coas')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('FZ08 forward-only: preserve settlement bank selection and mapping audit trail.');
    }
};
