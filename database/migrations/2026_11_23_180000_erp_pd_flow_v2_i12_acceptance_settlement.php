<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        foreach(['pur_v2_requests','pur_v2_request_events','pur_v2_i11_final_reviews',
            'pur_v2_i11_acceptance_drafts','pur_v2_i10_beneficiaries',
            'pur_v2_realizations','pur_v2_disbursements','pur_v2_tax_reviews',
            'pur_v2_shortfalls','pur_v2_surplus_returns','pur_v2_approval_tasks',
            'finance_general_postings','finance_treasury_accounts','finance_chart_of_accounts'] as $name) {
            if(!Schema::hasTable($name))throw new RuntimeException("I12 prerequisite tidak tersedia: {$name}");
        }
        if(!Schema::hasTable('pur_v2_i12_completions')){
            Schema::create('pur_v2_i12_completions',function(Blueprint $t):void{
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete()->unique();
                $t->foreignUlid('draft_id')->constrained('pur_v2_i11_acceptance_drafts')->restrictOnDelete()->unique();
                $t->foreignUlid('final_review_id')->constrained('pur_v2_i11_final_reviews')->restrictOnDelete();
                $t->string('company_code',32);$t->string('document_type',24);
                $t->string('status',24)->default('COMPLETED');
                $t->decimal('actual_total',20,2);$t->string('classification',12);
                $t->decimal('additional_amount',20,2)->default(0);
                $t->decimal('refund_amount',20,2)->default(0);
                $t->ulid('evidence_document_id');$t->char('evidence_sha256',64);
                $t->char('locked_snapshot_sha256',64);
                $t->date('completed_on');$t->text('completion_note');
                $t->ulid('completed_by_user_id');$t->ulid('completion_event_id')->unique();
                $t->timestamps();
                $t->index(['company_code','document_type','completed_on'],'pdv2_i12_completions_idx');
            });
        }
        if(!Schema::hasTable('pur_v2_i12_posting_intents')){
            Schema::create('pur_v2_i12_posting_intents',function(Blueprint $t):void{
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
                $t->foreignUlid('completion_id')->constrained('pur_v2_i12_completions')->restrictOnDelete();
                $t->string('company_code',32);$t->string('leg_code',32);
                $t->string('source_key',150)->unique();
                $t->string('status',32)->default('POLICY_REVIEW_REQUIRED');
                $t->decimal('amount',20,2);$t->char('snapshot_sha256',64);
                $t->string('accounting_model',32)->default('UNDECIDED');
                $t->string('policy_reference',120)->nullable();
                $t->ulid('general_posting_id')->nullable()->unique();
                $t->ulid('staged_by_user_id')->nullable();$t->timestamp('staged_at')->nullable();
                $t->timestamps();
                $t->unique(['request_id','leg_code'],'pdv2_i12_request_leg_uq');
                $t->index(['company_code','status','created_at'],'pdv2_i12_intent_status_idx');
            });
        }
    }
    public function down():void
    {
        // Retain acceptance and posting intent audit; no destructive schema rollback.
    }
};
