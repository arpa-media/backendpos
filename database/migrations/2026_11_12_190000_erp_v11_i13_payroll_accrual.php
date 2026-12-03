<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_v11_company_coas','finance_v11_i10_coa_gl_bridges','finance_payroll_posting_inbox','finance_general_postings','finance_payroll_recipient_snapshots','finance_payroll_pph21_lines'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("ERP V11 I13 dependency missing: {$table}");
        }
        if (!Schema::hasTable('finance_v11_i13_payroll_maps')) Schema::create('finance_v11_i13_payroll_maps',function(Blueprint $t): void {
            $t->ulid('id')->primary(); $t->char('mapping_key',64)->unique();
            $t->string('company_code',16)->index(); $t->char('outlet_id',26)->nullable()->index();
            $t->string('role',48); $t->char('v11_coa_id',26); $t->boolean('is_active')->default(true);
            $t->char('updated_by_user_id',26)->nullable(); $t->timestamps();
            $t->index(['company_code','role','is_active'],'erp11_i13_map_lookup');
        });
        if (!Schema::hasTable('finance_v11_i13_payroll_accruals')) Schema::create('finance_v11_i13_payroll_accruals',function(Blueprint $t):void {
            $t->ulid('id')->primary(); $t->char('payroll_posting_id',26)->unique();
            $t->char('general_posting_id',26)->nullable()->unique(); $t->string('company_code',16);
            $t->char('outlet_id',26)->nullable(); $t->string('status',24)->default('DRAFT');
            $t->string('source_fingerprint',64); $t->decimal('gross',20,2); $t->decimal('deductions',20,2);
            $t->decimal('net',20,2); $t->decimal('pph21',20,2); $t->decimal('bpjs_employee',20,2);
            $t->decimal('cashbon',20,2); $t->decimal('other_deductions',20,2);
            $t->unsignedInteger('recipient_count'); $t->char('posted_journal_id',26)->nullable();
            $t->char('reversal_journal_id',26)->nullable(); $t->char('created_by_user_id',26)->nullable();
            $t->timestamps(); $t->index(['company_code','outlet_id','status'],'erp11_i13_accrual_filter');
        });
        if (!Schema::hasTable('finance_v11_i13_payroll_payments')) Schema::create('finance_v11_i13_payroll_payments',function(Blueprint $t):void {
            $t->ulid('id')->primary(); $t->char('payroll_posting_id',26)->index();
            $t->char('general_posting_id',26)->nullable()->unique(); $t->string('idempotency_key',150)->unique();
            $t->string('company_code',16); $t->string('status',24)->default('DRAFT');
            $t->decimal('amount',20,2); $t->date('payment_date'); $t->char('bank_v11_coa_id',26);
            $t->string('bank_reference',160); $t->timestamp('transfer_confirmed_at');
            $t->char('posted_journal_id',26)->nullable(); $t->char('reversal_journal_id',26)->nullable();
            $t->char('created_by_user_id',26)->nullable(); $t->timestamps();
            $t->index(['payroll_posting_id','status'],'erp11_i13_payment_balance');
        });
    }
    public function down():void
    {
        // Refuse destructive rollback when a mapped account or accounting event exists.
        foreach (['finance_v11_i13_payroll_payments','finance_v11_i13_payroll_accruals','finance_v11_i13_payroll_maps'] as $table) {
            if (Schema::hasTable($table) && \Illuminate\Support\Facades\DB::table($table)->exists())
                throw new RuntimeException('I13 audit data exists. Reverse General Posting and perform an approved data migration before rollback.');
        }
        Schema::dropIfExists('finance_v11_i13_payroll_payments');
        Schema::dropIfExists('finance_v11_i13_payroll_accruals');
        Schema::dropIfExists('finance_v11_i13_payroll_maps');
    }
};
