<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_companies','finance_v11_company_coas','finance_chart_of_accounts',
            'pur_v2_requests','users','finance_treasury_accounts'] as $name) {
            if (!Schema::hasTable($name)) throw new RuntimeException('I12-HF04 prerequisite missing: '.$name);
        }
        if (!Schema::hasTable('finance_pd_v2_cross_code_reviews')) {
            Schema::create('finance_pd_v2_cross_code_reviews', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code',16)->index();
                $t->char('request_id',26)->index();
                $t->char('outlet_id',26)->nullable();
                $t->string('role',24);
                $t->string('category_code',32);
                $t->char('treasury_account_id',26)->nullable();
                $t->char('scope_key',64)->index();
                $t->char('v11_coa_id',26);
                $t->char('legacy_coa_id',26);
                $t->string('v11_code',32);
                $t->string('legacy_code',32);
                $t->string('account_type',40);
                $t->string('account_purpose',60);
                $t->char('snapshot_sha256',64);
                $t->string('status',40)->default('PROPOSED')->index();
                $t->text('proposal_reason');
                $t->string('evidence_reference',160);
                $t->boolean('bank_identity_attested')->default(false);
                $t->char('proposed_by_user_id',26);
                $t->char('decided_by_user_id',26)->nullable();
                $t->text('decision_note')->nullable();
                $t->timestamp('decided_at')->nullable();
                $t->timestamps();
                $t->unique(['request_id','role','v11_coa_id','legacy_coa_id'],'pdv2hf04_pair_unique');
                $t->index(['company_code','request_id','role','status'],'pdv2hf04_queue_idx');
            });
        }
        if (!Schema::hasTable('finance_pd_v2_cross_code_events')) {
            Schema::create('finance_pd_v2_cross_code_events',static function(Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('review_id',26)->index();
                $t->string('event_type',32);
                $t->char('actor_user_id',26);
                $t->char('before_status',40)->nullable();
                $t->char('after_status',40);
                $t->char('snapshot_sha256',64);
                $t->timestamp('created_at');
            });
        }
    }

    public function down(): void
    {
        foreach (['finance_pd_v2_cross_code_events','finance_pd_v2_cross_code_reviews'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('I12-HF04 rollback refused: approvals/audit already exist. Use forward migration.');
            }
        }
        Schema::dropIfExists('finance_pd_v2_cross_code_events');
        Schema::dropIfExists('finance_pd_v2_cross_code_reviews');
    }
};
