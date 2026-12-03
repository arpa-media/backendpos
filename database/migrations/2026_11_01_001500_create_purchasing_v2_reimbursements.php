<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void {
        if(!Schema::hasTable('pur_v2_reimbursements')) Schema::create('pur_v2_reimbursements',function(Blueprint $t):void {
            $t->foreignUlid('request_id')->primary()->constrained('pur_v2_requests')->restrictOnDelete();
            $t->decimal('total_paid',20,2);$t->unsignedInteger('claim_revision')->default(1);
            $t->string('payee_bank',120);$t->string('payee_name',180);
            $t->text('payee_account_encrypted');$t->char('payee_account_hash',64);
            $t->date('paid_by_requester_on');$t->string('vendor_name',180)->nullable();
            $t->text('purpose_note')->nullable();
            $t->string('finance_treasury_account_id',80)->nullable();
            $t->json('finance_review_snapshot')->nullable();
            $t->ulid('finance_reviewer_user_id')->nullable();
            $t->ulid('finance_approver_user_id')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
        });
        if(!Schema::hasTable('pur_v2_reimbursement_lines')) Schema::create('pur_v2_reimbursement_lines',function(Blueprint $t):void {
            $t->ulid('id')->primary();$t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
            $t->unsignedSmallInteger('line_no');$t->string('item_name',255);$t->decimal('qty',18,4);
            $t->string('uom',64);$t->decimal('paid_unit_price',20,2);$t->decimal('paid_total',20,2);
            $t->text('notes')->nullable();$t->timestamps();$t->unique(['request_id','line_no'],'pur_v2_reim_line_uq');
        });
        if(!Schema::hasTable('pur_v2_reimbursement_documents')) Schema::create('pur_v2_reimbursement_documents',function(Blueprint $t):void {
            $t->ulid('id')->primary();$t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
            $t->string('kind',32);$t->unsignedInteger('claim_revision')->default(1);$t->string('disk',32)->default('local');$t->string('path',500);
            $t->string('original_name',255);$t->string('mime',100);$t->unsignedBigInteger('bytes');
            $t->char('sha256',64);$t->ulid('uploaded_by_user_id');$t->timestamps();
            $t->index(['request_id','kind'],'pur_v2_reim_doc_kind_idx');
        });
        if(!Schema::hasTable('pur_v2_reimbursement_payouts')) Schema::create('pur_v2_reimbursement_payouts',function(Blueprint $t):void {
            $t->ulid('id')->primary();$t->foreignUlid('request_id')->unique()->constrained('pur_v2_requests')->restrictOnDelete();
            $t->string('company_code',32);$t->string('treasury_account_id',80);
            $t->decimal('amount',20,2);$t->date('transferred_on');$t->string('bank_reference',120);
            $t->string('proof_disk',32);$t->string('proof_path',500);$t->char('proof_sha256',64);
            $t->string('proof_mime',100);$t->string('proof_name',255);
            $t->ulid('released_by_user_id');$t->ulid('release_event_id');
            $t->string('gl_status',32)->default('NOT_POSTED');$t->string('gl_source_key',160)->unique();
            $t->timestamps();$t->unique(['company_code','treasury_account_id','bank_reference'],'pur_v2_reim_ref_uq');
        });
    }
    public function down():void {
        Schema::dropIfExists('pur_v2_reimbursement_payouts');
        Schema::dropIfExists('pur_v2_reimbursement_documents');
        Schema::dropIfExists('pur_v2_reimbursement_lines');
        Schema::dropIfExists('pur_v2_reimbursements');
    }
};
