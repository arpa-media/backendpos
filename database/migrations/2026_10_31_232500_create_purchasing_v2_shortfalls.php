<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive I11: shortfall, approval, transfer and confirmation in one append-safe sidecar. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['pur_v2_requests','pur_v2_realizations','pur_v2_request_events',
            'pur_v2_approval_tasks','pur_v2_disbursements'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("Migration I02–I10 belum lengkap: {$table}");
        }
        if (!Schema::hasTable('pur_v2_shortfalls')) {
            Schema::create('pur_v2_shortfalls',function(Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
                $t->foreignUlid('realization_id')->constrained('pur_v2_realizations')->restrictOnDelete();
                $t->unsignedSmallInteger('round_no');
                $t->string('company_code',32);
                $t->char('currency',3)->default('IDR');
                $t->decimal('initial_released_amount',20,2);
                $t->decimal('realization_actual_total',20,2);
                $t->decimal('shortfall_amount',20,2);
                $t->ulid('funding_treasury_account_id');
                $t->json('funding_account_snapshot');
                $t->string('status',32)->default('PENDING_APPROVAL');
                $t->text('reviewer_note')->nullable();
                $t->ulid('proposed_by_user_id');
                $t->ulid('approval_task_id')->unique();
                $t->ulid('propose_event_id')->unique();
                $t->timestamp('proposed_at');
                $t->ulid('approved_by_user_id')->nullable();
                $t->ulid('decision_event_id')->nullable()->unique();
                $t->text('decision_note')->nullable();
                $t->timestamp('decided_at')->nullable();
                $t->date('transferred_on')->nullable();
                $t->string('bank_transfer_reference',120)->nullable();
                $t->string('proof_storage_path',400)->nullable();
                $t->string('proof_original_name',255)->nullable();
                $t->string('proof_mime_type',80)->nullable();
                $t->unsignedBigInteger('proof_size_bytes')->nullable();
                $t->char('proof_sha256',64)->nullable();
                $t->ulid('released_by_user_id')->nullable();
                $t->ulid('release_event_id')->nullable()->unique();
                $t->timestamp('released_at')->nullable();
                $t->decimal('confirmed_amount',20,2)->nullable();
                $t->ulid('confirmed_by_user_id')->nullable();
                $t->text('confirmation_note')->nullable();
                $t->string('confirmation_proof_path',400)->nullable();
                $t->string('confirmation_proof_name',255)->nullable();
                $t->string('confirmation_proof_mime',80)->nullable();
                $t->unsignedBigInteger('confirmation_proof_size')->nullable();
                $t->char('confirmation_proof_sha256',64)->nullable();
                $t->ulid('confirmation_event_id')->nullable()->unique();
                $t->timestamp('confirmed_at')->nullable();
                $t->timestamps();
                $t->unique(['request_id','round_no'],'pur_v2_shortfall_req_round_uq');
                $t->index(['company_code','status','created_at'],'pur_v2_shortfall_company_status_idx');
                $t->index(['request_id','status'],'pur_v2_shortfall_req_status_idx');
                $t->unique(['company_code','funding_treasury_account_id','bank_transfer_reference'],'pur_v2_shortfall_bank_ref_uq');
            });
        }
    }
    public function down(): void
    {
        // Preserve financial evidence; reset through audited domain-specific CLI in I18.
    }
};
