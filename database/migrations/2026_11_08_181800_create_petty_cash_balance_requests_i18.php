<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('finance_petty_cash_balance_requests_i18')) return;
        Schema::create('finance_petty_cash_balance_requests_i18', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->char('outlet_id', 26)->index();
            $table->string('company_code', 16)->nullable();
            $table->date('business_date')->index();
            $table->decimal('amount', 18, 2);
            $table->string('reason', 1000);
            $table->string('status', 24)->default('PENDING')->index();
            $table->char('requested_by', 26)->index();
            $table->char('reviewed_by', 26)->nullable()->index();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('finance_note', 1000)->nullable();
            $table->uuid('request_key')->unique('fin_pc_i18_request_key_uq');
            $table->timestamps();
            $table->index(['outlet_id', 'business_date', 'status'], 'fin_pc_i18_scope_date_status_idx');
            $table->index(['requested_by', 'status'], 'fin_pc_i18_requester_status_idx');
        });
    }
    public function down(): void
    {
        // Manual approval history is a financial audit artifact. Explicit rollback
        // is intentionally non-destructive; never drop financial requests silently.
    }
};
