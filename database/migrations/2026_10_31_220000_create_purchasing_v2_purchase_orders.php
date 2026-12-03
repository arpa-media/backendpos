<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sidecar PO + provisional AP. Never modifies legacy PO, journal, treasury or stock. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['pur_v2_requests','pur_v2_request_items','pur_v2_approval_tasks','pur_v2_request_events','pur_v2_finance_reviews'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("Migration I02–I07 belum lengkap: {$table}");
        }
        if (!Schema::hasTable('pur_v2_purchase_orders')) {
            Schema::create('pur_v2_purchase_orders', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete()->unique();
                $t->string('order_number', 64)->unique();
                $t->string('company_code', 32);
                $t->string('source_chamber', 40);
                $t->string('category_code', 40);
                $t->char('currency', 3)->default('IDR');
                $t->decimal('estimated_total', 20, 2);
                $t->json('item_snapshot');
                $t->json('review_snapshot');
                $t->ulid('finance_review_id');
                $t->ulid('approver_user_id');
                $t->ulid('approval_task_id')->unique();
                $t->ulid('issue_event_id')->unique();
                $t->string('status', 32)->default('ISSUED');
                $t->timestamp('issued_at');
                $t->timestamps();
                $t->index(['company_code','issued_at'], 'pur_v2_po_company_date_idx');
            });
        }
        if (!Schema::hasTable('pur_v2_ap_liabilities')) {
            Schema::create('pur_v2_ap_liabilities', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete()->unique();
                $t->foreignUlid('purchase_order_id')->constrained('pur_v2_purchase_orders')->restrictOnDelete()->unique();
                $t->string('liability_number', 64)->unique();
                $t->string('source_key', 120)->unique();
                $t->string('company_code', 32);
                $t->char('currency', 3)->default('IDR');
                $t->decimal('provisional_amount', 20, 2);
                $t->decimal('settled_amount', 20, 2)->default(0);
                $t->string('status', 40)->default('PROVISIONAL_UNPAID');
                // GL must never be reported as posted on the basis of this sidecar alone.
                $t->string('gl_posting_status', 32)->default('NOT_POSTED');
                $t->string('gl_posting_source_key', 140)->unique();
                $t->ulid('recognized_by_event_id');
                $t->timestamp('recognized_at');
                $t->timestamps();
                $t->index(['company_code','status'], 'pur_v2_ap_company_status_idx');
            });
        }
    }

    public function down(): void
    {
        // Audit-safe: PO and AP issuance is an accounting-sensitive event.
        // Do not destroy historical approvals with an automatic rollback.
    }
};
