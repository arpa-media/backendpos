<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** I12 is append-only: corrections preserve every previous proof and decision. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['pur_v2_requests','pur_v2_realizations','pur_v2_disbursements',
            'pur_v2_request_events','pur_v2_approval_tasks','pur_v2_shortfalls'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("Jalankan migration sampai I11 sebelum I12: {$table}");
        }
        if (!Schema::hasTable('pur_v2_surplus_returns')) {
            Schema::create('pur_v2_surplus_returns', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
                $t->foreignUlid('realization_id')->constrained('pur_v2_realizations')->restrictOnDelete();
                $t->unsignedSmallInteger('round_no');
                $t->string('company_code',32);
                $t->char('currency',3)->default('IDR');
                $t->decimal('initial_released_amount',20,2);
                $t->decimal('realization_actual_total',20,2);
                $t->decimal('surplus_amount',20,2);
                $t->ulid('receiving_treasury_account_id');
                $t->json('receiving_account_snapshot');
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
                $t->ulid('latest_proof_id')->nullable();
                $t->unsignedSmallInteger('proof_attempts')->default(0);
                $t->ulid('verified_by_user_id')->nullable();
                $t->ulid('verify_event_id')->nullable()->unique();
                $t->decimal('verified_amount',20,2)->nullable();
                $t->date('received_on')->nullable();
                $t->string('bank_statement_reference',120)->nullable();
                $t->timestamp('verified_at')->nullable();
                $t->timestamps();
                $t->unique(['request_id','round_no'],'pur_v2_surplus_request_round_unique');
                $t->index(['company_code','status','created_at'],'pur_v2_surplus_company_state_idx');
            });
        }
        if (!Schema::hasTable('pur_v2_surplus_return_proofs')) {
            Schema::create('pur_v2_surplus_return_proofs', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->foreignUlid('surplus_return_id')->constrained('pur_v2_surplus_returns')->restrictOnDelete();
                $t->unsignedSmallInteger('attempt_no');
                $t->string('company_code',32);
                $t->ulid('receiving_treasury_account_id');
                $t->decimal('claimed_amount',20,2);
                $t->date('transferred_on');
                $t->string('bank_transfer_reference',120);
                $t->string('storage_path',400);
                $t->string('original_name',255);
                $t->string('mime_type',80);
                $t->unsignedBigInteger('size_bytes');
                $t->char('sha256',64);
                $t->text('requester_note')->nullable();
                $t->string('status',24)->default('PENDING_VERIFICATION');
                $t->ulid('submitted_by_user_id');
                $t->ulid('upload_event_id')->unique();
                $t->timestamp('submitted_at');
                $t->text('correction_reason')->nullable();
                $t->ulid('correction_by_user_id')->nullable();
                $t->ulid('correction_event_id')->nullable()->unique();
                $t->timestamp('corrected_at')->nullable();
                $t->timestamps();
                $t->unique(['surplus_return_id','attempt_no'],'pur_v2_surplus_proof_attempt_uq');
                $t->index(['company_code','status'],'pur_v2_surplus_proof_company_idx');
            });
        }
        if (!Schema::hasTable('pur_v2_surplus_reference_claims')) {
            Schema::create('pur_v2_surplus_reference_claims', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->foreignUlid('surplus_return_id')->constrained('pur_v2_surplus_returns')->restrictOnDelete();
                $t->string('company_code',32);
                $t->ulid('receiving_treasury_account_id');
                $t->string('bank_transfer_reference',120);
                $t->timestamps();
                $t->unique(['company_code','receiving_treasury_account_id','bank_transfer_reference'], 'pur_v2_surplus_return_ref_unique');
            });
        }
    }
    public function down(): void
    {
        // This migration holds financial evidence; use audited reset CLI in I18, not schema rollback.
    }
};
