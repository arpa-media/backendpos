<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('finance_petty_cash_daily_confirmations_i19')) {
            return;
        }
        Schema::create('finance_petty_cash_daily_confirmations_i19', function (Blueprint $table): void {
            $table->char('outlet_id', 26);
            $table->date('business_date');
            $table->string('note', 500)->default('Tidak ada pengeluaran Petty Cash pada tanggal ini.');
            $table->timestamp('confirmed_at')->nullable();
            $table->string('confirmed_by', 64)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_by', 64)->nullable();
            $table->timestamps();
            $table->primary(['outlet_id', 'business_date'], 'fin_pc_i19_outlet_date_pk');
        });
    }

    public function down(): void
    {
        // Audit confirmation history is intentionally retained on rollback.
    }
};
