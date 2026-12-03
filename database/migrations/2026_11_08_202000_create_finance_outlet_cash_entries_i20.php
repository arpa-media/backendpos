<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('finance_outlet_cash_entries_i20')) {
            Schema::create('finance_outlet_cash_entries_i20', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('outlet_id', 26);
                $t->string('company_code', 16)->nullable();
                $t->date('business_date');
                $t->time('entry_time_local')->nullable();
                $t->string('entry_type', 32); // PETTY_CASH_TOPUP | MODAL_SET | MAGIC_SET
                $t->decimal('amount', 18, 2);
                $t->string('note', 1000);
                $t->char('request_id', 26)->nullable()->unique('fin_cash_i20_request_once_uq');
                $t->uuid('entry_key')->unique('fin_cash_i20_entry_key_uq');
                $t->string('journal_status', 24)->default('NOT_POSTED');
                $t->char('created_by', 26);
                $t->timestamps();
                $t->index(['outlet_id', 'business_date', 'entry_type'], 'fin_cash_i20_outlet_date_idx');
            });
        }
        if (Schema::hasTable('finance_petty_cash_balance_requests_i18')) {
            if (!Schema::hasColumn('finance_petty_cash_balance_requests_i18', 'fulfilled_by')) {
                Schema::table('finance_petty_cash_balance_requests_i18', fn (Blueprint $t) => $t->char('fulfilled_by', 26)->nullable());
            }
            if (!Schema::hasColumn('finance_petty_cash_balance_requests_i18', 'fulfilled_at')) {
                Schema::table('finance_petty_cash_balance_requests_i18', fn (Blueprint $t) => $t->timestamp('fulfilled_at')->nullable());
            }
        }
    }

    public function down(): void
    {
        // Cash entries and fulfillment audits are deliberately retained on rollback.
    }
};
