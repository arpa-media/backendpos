<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        foreach (['pur_v2_requests','pur_v2_request_events','pur_v2_approval_tasks',
            'pur_v2_realizations','pur_v2_purchase_orders','pur_v2_disbursements',
            'pur_v2_tax_reviews','pur_v2_tax_documents','pur_v2_realization_documents',
            'pur_v2_realization_lines','pur_v2_shortfalls','pur_v2_surplus_returns',
            'pur_v2_ap_liabilities','pur_v2_final_reviews','pur_v2_goods_receipts',
            'pur_v2_finance_settlements','pur_v2_ga_reviews',
            'pur_v2_i09_reviewer_snapshots','pur_v2_i10_beneficiaries'] as $name) {
            if (!Schema::hasTable($name)) throw new RuntimeException("I11 prerequisite belum tersedia: {$name}");
        }
        // Cutover cannot strand pending/rejected legacy final tasks after I11 guards I14 writes.
        $legacyOpen=DB::table('pur_v2_final_reviews')
            ->whereIn('status',['PENDING_APPROVAL','REJECTED'])->count();
        if($legacyOpen>0) throw new RuntimeException(
            "SAFE STOP: {$legacyOpen} Final Review I14 legacy masih terbuka; selesaikan/audit sebelum migrasi I11."
        );
        if (!Schema::hasTable('pur_v2_i11_final_reviews')) {
            Schema::create('pur_v2_i11_final_reviews',function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
                $t->foreignUlid('realization_id')->constrained('pur_v2_realizations')->restrictOnDelete();
                $t->foreignUlid('tax_review_id')->constrained('pur_v2_tax_reviews')->restrictOnDelete();
                $t->string('company_code',32);
                $t->unsignedSmallInteger('round_no');
                $t->string('status',24); // PENDING_APPROVAL / REJECTED / APPROVED
                $t->json('locked_snapshot');$t->char('snapshot_sha256',64);
                $t->ulid('reviewer_user_id');$t->text('reviewer_note')->nullable();
                $t->ulid('review_event_id')->unique();
                $t->ulid('approval_task_id')->unique();
                $t->ulid('approver_user_id')->nullable();$t->text('approver_note')->nullable();
                $t->ulid('decision_event_id')->nullable()->unique();$t->timestamp('decided_at')->nullable();
                $t->timestamps();
                $t->unique(['request_id','round_no'],'pdv2_i11_review_round_uq');
                $t->index(['company_code','status','created_at'],'pdv2_i11_review_status_idx');
            });
        }
        if (!Schema::hasTable('pur_v2_i11_acceptance_drafts')) {
            Schema::create('pur_v2_i11_acceptance_drafts',function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete()->unique();
                $t->foreignUlid('final_review_id')->constrained('pur_v2_i11_final_reviews')->restrictOnDelete()->unique();
                $t->string('company_code',32);
                $t->string('document_type',24); // GOODS_RECEIPT / SERVICE_ACCEPTANCE
                $t->string('draft_reference',64)->unique(); // provisional; I13 assigns final number
                $t->string('status',24)->default('DRAFT');
                $t->decimal('actual_total',20,2);
                $t->json('locked_snapshot');$t->char('snapshot_sha256',64);
                $t->ulid('approved_by_user_id');$t->ulid('approval_event_id')->unique();
                $t->timestamps();
                $t->index(['company_code','document_type','status'],'pdv2_i11_draft_idx');
            });
        }
    }
    public function down():void
    {
        // Financial review and acceptance evidence is append-only/preserved on rollback.
    }
};
