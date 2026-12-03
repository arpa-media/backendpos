<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('erp_ra_hf04_treasury_identity_audits')) return;
        foreach (['finance_treasury_accounts', 'pur_v2_disbursements', 'users'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('HF04 prerequisite missing: '.$table);
        }
        Schema::create('erp_ra_hf04_treasury_identity_audits', static function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('company_code', 16);
            $t->char('request_id', 26);
            $t->char('treasury_account_id', 26);
            $t->char('actor_user_id', 26);
            $t->char('before_hmac', 64);
            $t->char('after_hmac', 64);
            $t->json('before_flags');
            $t->json('after_flags');
            $t->string('evidence_reference', 160);
            $t->text('reason');
            $t->timestamp('created_at');
            $t->index(['company_code', 'request_id'], 'rahf04_company_request');
            $t->index(['treasury_account_id', 'created_at'], 'rahf04_bank_audit');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('HF04 audit history must be retained; no automatic DROP or DB rollback.');
    }
};
