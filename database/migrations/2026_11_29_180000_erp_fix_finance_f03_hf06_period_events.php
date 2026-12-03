<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive and forward-only. No live period status is changed by this migration. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_v1_i06_period_controls', 'finance_companies', 'users'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException('F03-HF06 missing required table: '.$table);
            }
        }
        if (Schema::hasTable('finance_f03_hf06_period_events')) {
            throw new RuntimeException('F03-HF06 period event table already exists; review schema drift.');
        }
        Schema::create('finance_f03_hf06_period_events', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->string('company_code', 16);
            $t->char('period_ym', 7);
            $t->boolean('previous_is_locked')->nullable();
            $t->boolean('new_is_locked');
            $t->string('approval_reference', 180);
            $t->char('actor_user_id', 26);
            $t->char('plan_sha256', 64);
            $t->timestamp('created_at');
            $t->index(['company_code','period_ym','created_at'], 'f03hf06_period_history_idx');
            $t->foreign('company_code', 'f03hf06_period_company_fk')
                ->references('code')->on('finance_companies')->restrictOnDelete();
            $t->foreign('actor_user_id', 'f03hf06_period_actor_fk')
                ->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('F03-HF06 period event audit is immutable; no automatic rollback.');
    }
};
