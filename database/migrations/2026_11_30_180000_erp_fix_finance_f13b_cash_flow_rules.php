<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        foreach(['finance_v11_company_coas','finance_pt_journal_entries','finance_pt_journal_lines'] as $required) {
            if(!Schema::hasTable($required)) throw new RuntimeException("F13-B requires {$required}.");
        }
        if(!Schema::hasTable('finance_f13_cash_flow_rules')) {
            Schema::create('finance_f13_cash_flow_rules',function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->string('company_code',16);
                $t->char('company_coa_id',26);
                $t->boolean('is_cash_account')->default(false);
                $t->string('cash_flow_section',20)->nullable();
                $t->char('updated_by_user_id',26)->nullable();
                $t->timestamps();
                $t->unique(['company_code','company_coa_id'],'f13b_cf_coa_unique');
                $t->foreign(['company_code','company_coa_id'],'f13b_cf_account_fk')
                    ->references(['company_code','id'])->on('finance_v11_company_coas')->restrictOnDelete();
            });
        }
        if(!Schema::hasTable('finance_f13_cash_flow_rule_audits')) {
            Schema::create('finance_f13_cash_flow_rule_audits',function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->char('rule_id',26);
                $t->json('before_value')->nullable();
                $t->json('after_value');
                $t->char('actor_user_id',26)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->foreign('rule_id','f13b_cf_audit_rule_fk')->references('id')->on('finance_f13_cash_flow_rules')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('F13-B cash-flow classifications are forward-only audit evidence. Never silently drop them.');
    }
};
