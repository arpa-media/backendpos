<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive PT CoA identity; leave historical legacy account_id and snapshots intact. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_expense_report_items', 'finance_v11_company_coas'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException('F12-B: prerequisite table missing: '.$table);
            }
        }
        if (!Schema::hasColumn('finance_expense_report_items', 'v11_coa_id')) {
            Schema::table('finance_expense_report_items', function (Blueprint $table): void {
                $table->char('v11_coa_id', 26)->nullable()->index('fin_f12b_exp_v11_coa_idx');
                $table->foreign('v11_coa_id', 'fin_f12b_exp_v11_coa_fk')
                    ->references('id')->on('finance_v11_company_coas')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('F12-B forward-only: historical Expense Report CoA identity must be preserved.');
    }
};
