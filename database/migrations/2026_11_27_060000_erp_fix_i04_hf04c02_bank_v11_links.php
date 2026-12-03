<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bank master association only; installation must never create GP or GL. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_treasury_accounts', 'finance_v11_company_coas'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('HF04C02 requires '.$table);
        }
        if (Schema::hasTable('erp_fix_i04_hf04c02_bank_v11_links')) return;
        Schema::create('erp_fix_i04_hf04c02_bank_v11_links', static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('company_code', 16);
            $table->char('treasury_account_id', 26);
            $table->char('v11_coa_id', 26);
            $table->string('actor_nisj', 32);
            $table->char('identity_sha256', 64);
            $table->char('plan_sha256', 64);
            $table->timestamps();
            $table->unique('treasury_account_id', 'hf04c02_bank_unique');
            $table->unique(['company_code', 'v11_coa_id'], 'hf04c02_v11_unique');
            $table->foreign('treasury_account_id', 'hf04c02_treasury_fk')
                ->references('id')->on('finance_treasury_accounts')->restrictOnDelete();
            $table->foreign('v11_coa_id', 'hf04c02_v11_fk')
                ->references('id')->on('finance_v11_company_coas')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Preserve explicit reviewer bank COA provenance on rollback.
    }
};
