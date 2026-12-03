<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** I07: private reviewer decision snapshot; never alters legacy PO/GR/GL. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('pur_v2_requests') || !Schema::hasTable('pur_v2_approval_tasks')
            || !Schema::hasTable('pur_v2_request_events')) {
            throw new RuntimeException('Apply migration Purchasing V2 I02 sebelum I07.');
        }
        if (Schema::hasTable('pur_v2_finance_reviews')) return;
        Schema::create('pur_v2_finance_reviews', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
            $table->unsignedSmallInteger('round_no');
            $table->string('decision', 16); // APPROVE or REJECT
            $table->date('needed_on')->nullable();
            $table->date('estimated_payment_on')->nullable();
            // ID is a snapshot/reference, NOT a FK to active treasury master.
            $table->char('funding_treasury_account_id', 26)->nullable();
            $table->json('funding_account_snapshot')->nullable();
            $table->text('reviewer_note')->nullable();
            $table->ulid('reviewer_user_id');
            $table->ulid('approval_task_id');
            $table->ulid('decision_event_id');
            $table->timestamp('decided_at');
            $table->timestamps();
            $table->unique(['request_id', 'round_no'], 'pur_v2_review_req_round_uq');
            $table->unique('approval_task_id', 'pur_v2_review_task_uq');
            $table->unique('decision_event_id', 'pur_v2_review_event_uq');
            $table->index(['reviewer_user_id', 'decided_at'], 'pur_v2_review_actor_date_idx');
        });
    }

    public function down(): void
    {
        // Never run down() against a live V2 approval history.
        Schema::dropIfExists('pur_v2_finance_reviews');
    }
};
