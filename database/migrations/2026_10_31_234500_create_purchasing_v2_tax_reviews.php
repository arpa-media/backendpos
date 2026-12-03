<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['pur_v2_requests','pur_v2_realizations','pur_v2_request_events','pur_v2_approval_tasks'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("Migration I02–I10 diperlukan: {$table}");
        }
        if (!Schema::hasTable('pur_v2_tax_reviews')) {
            Schema::create('pur_v2_tax_reviews', function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete()->unique();
                $t->foreignUlid('realization_id')->constrained('pur_v2_realizations')->restrictOnDelete();
                $t->string('company_code',32);
                $t->unsignedSmallInteger('review_round')->default(1);
                $t->string('status',32)->default('AWAITING_DOCUMENTS');
                $t->string('vendor_name',255);
                $t->string('vendor_type',16);
                $t->string('vendor_reference',120)->nullable();
                $t->text('vendor_address')->nullable();
                $t->text('vendor_npwp_ciphertext')->nullable();
                $t->text('vendor_nik_ciphertext')->nullable();
                $t->decimal('dpp',20,2);
                $t->unsignedSmallInteger('ppn_rate_bps');
                $t->decimal('ppn_amount',20,2);
                $t->unsignedSmallInteger('pph_rate_bps');
                $t->decimal('pph_amount',20,2);
                $t->decimal('invoice_total',20,2);
                $t->decimal('net_after_withholding',20,2);
                $t->json('required_document_types');
                $t->text('reviewer_note')->nullable();
                $t->ulid('reviewer_user_id');
                $t->ulid('current_approval_task_id')->nullable();
                $t->ulid('review_event_id')->nullable();
                $t->ulid('submit_event_id')->nullable();
                $t->ulid('approver_user_id')->nullable();
                $t->text('approver_note')->nullable();
                $t->timestamp('decided_at')->nullable();
                $t->timestamps();
                $t->index(['company_code','status','updated_at'],'pur_v2_tax_company_status_idx');
            });
        }
        if (!Schema::hasTable('pur_v2_tax_documents')) {
            Schema::create('pur_v2_tax_documents', function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->foreignUlid('tax_review_id')->constrained('pur_v2_tax_reviews')->restrictOnDelete();
                $t->unsignedSmallInteger('review_round');
                $t->string('document_type',24);
                $t->unsignedSmallInteger('version_no');
                $t->string('status',24)->default('PENDING_REVIEW');
                $t->string('storage_disk',20)->default('local');
                $t->string('storage_path',400);
                $t->string('original_name',255);
                $t->string('mime_type',80);
                $t->unsignedBigInteger('size_bytes');
                $t->char('sha256',64);
                $t->ulid('uploaded_by_user_id');
                $t->ulid('upload_event_id')->unique();
                $t->text('correction_reason')->nullable();
                $t->ulid('checked_by_user_id')->nullable();
                $t->timestamp('checked_at')->nullable();
                $t->timestamps();
                $t->unique(['tax_review_id','review_round','document_type','version_no'],'pur_v2_tax_document_revision_uq');
                $t->index(['tax_review_id','document_type','status'],'pur_v2_tax_doc_review_type_idx');
            });
        }
        if (!Schema::hasTable('pur_v2_tax_approval_decisions')) {
            Schema::create('pur_v2_tax_approval_decisions',function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->foreignUlid('tax_review_id')->constrained('pur_v2_tax_reviews')->restrictOnDelete();
                $t->unsignedSmallInteger('review_round');
                $t->ulid('approval_task_id')->unique();
                $t->string('decision',12);
                $t->text('reason')->nullable();
                $t->ulid('approver_user_id');
                $t->ulid('decision_event_id')->unique();
                $t->timestamp('decided_at');
                $t->timestamps();
                $t->unique(['tax_review_id','review_round'],'pur_v2_tax_review_decision_uq');
            });
        }
    }
    public function down(): void
    {
        // Identity and tax evidence are retained. Reset only through the audited I18 reset procedure.
    }
};
