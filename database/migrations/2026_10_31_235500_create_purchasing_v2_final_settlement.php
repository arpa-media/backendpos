<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive final-review, document and settlement sidecar. No legacy table mutation. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['pur_v2_requests','pur_v2_approval_tasks','pur_v2_request_events','pur_v2_realizations',
            'pur_v2_tax_reviews','pur_v2_disbursements','pur_v2_purchase_orders','pur_v2_ap_liabilities',
            'pur_v2_shortfalls','pur_v2_surplus_returns'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('Jalankan migration I02–I13 sebelum I14: '.$table);
        }
        if (!Schema::hasTable('pur_v2_final_reviews')) {
            Schema::create('pur_v2_final_reviews',function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete()->unique();
                $t->foreignUlid('realization_id')->constrained('pur_v2_realizations')->restrictOnDelete();
                $t->foreignUlid('tax_review_id')->constrained('pur_v2_tax_reviews')->restrictOnDelete();
                $t->string('company_code',32);$t->unsignedSmallInteger('round_no')->default(1);
                $t->string('status',24)->default('PENDING_APPROVAL');
                $t->json('financial_snapshot');$t->char('snapshot_sha256',64);
                $t->text('reviewer_note')->nullable();$t->ulid('reviewer_user_id');
                $t->ulid('review_event_id')->unique();$t->ulid('approval_task_id')->nullable()->unique();
                $t->ulid('approver_user_id')->nullable();$t->text('approver_note')->nullable();
                $t->ulid('decision_event_id')->nullable()->unique();$t->timestamp('decided_at')->nullable();
                $t->timestamps();$t->index(['company_code','status','updated_at'],'pur_v2_final_review_company_idx');
            });
        }
        if (!Schema::hasTable('pur_v2_goods_receipts')) {
            Schema::create('pur_v2_goods_receipts',function(Blueprint $t):void {
                $t->ulid('id')->primary();$t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete()->unique();
                $t->foreignUlid('purchase_order_id')->constrained('pur_v2_purchase_orders')->restrictOnDelete()->unique();
                $t->foreignUlid('realization_id')->constrained('pur_v2_realizations')->restrictOnDelete()->unique();
                $t->foreignUlid('final_review_id')->constrained('pur_v2_final_reviews')->restrictOnDelete()->unique();
                $t->string('goods_receipt_number',64)->unique();$t->string('company_code',32);
                $t->string('category_code',40);$t->string('status',32)->default('COMPLETED');
                $t->decimal('actual_total',20,2);$t->json('line_snapshot');$t->json('document_snapshot');
                $t->json('financial_snapshot');$t->char('snapshot_sha256',64);
                $t->ulid('approved_by_user_id');$t->ulid('approval_event_id')->unique();$t->timestamp('completed_at');
                $t->timestamps();$t->index(['company_code','completed_at'],'pur_v2_gr_company_date_idx');
            });
        }
        if (!Schema::hasTable('pur_v2_finance_settlements')) {
            Schema::create('pur_v2_finance_settlements',function(Blueprint $t):void {
                $t->ulid('id')->primary();$t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete()->unique();
                $t->foreignUlid('goods_receipt_id')->constrained('pur_v2_goods_receipts')->restrictOnDelete()->unique();
                $t->foreignUlid('ap_liability_id')->constrained('pur_v2_ap_liabilities')->restrictOnDelete()->unique();
                $t->string('company_code',32);$t->string('status',36)->default('PENDING_POSTING');
                $t->string('settlement_number',64)->unique();$t->decimal('actual_amount',20,2);
                $t->json('account_mapping_snapshot')->nullable();$t->char('mapping_sha256',64)->nullable();
                $t->ulid('posted_by_user_id')->nullable();$t->ulid('settle_event_id')->nullable()->unique();
                $t->timestamp('posted_at')->nullable();$t->timestamps();
                $t->index(['company_code','status','created_at'],'pur_v2_fin_settlement_company_idx');
            });
        }
        if (!Schema::hasTable('pur_v2_settlement_legs')) {
            Schema::create('pur_v2_settlement_legs',function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->foreignUlid('settlement_id')->constrained('pur_v2_finance_settlements')->restrictOnDelete();
                $t->string('leg_code',32);$t->string('source_key',150)->unique();
                $t->decimal('amount',20,2);$t->json('line_snapshot');
                $t->ulid('general_posting_id')->unique();$t->ulid('journal_entry_id')->unique();
                $t->string('journal_no',80);$t->timestamp('posted_at');$t->timestamps();
                $t->unique(['settlement_id','leg_code'],'pur_v2_settlement_leg_unique');
            });
        }
    }
    public function down(): void
    {
        // Accounting/GR evidence is never removed by routine rollback. See I18 audit reset.
    }
};
