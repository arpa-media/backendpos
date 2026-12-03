<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** I09 sidecar for one initial PO release. Never touches GL or legacy payments. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['pur_v2_requests','pur_v2_request_events','pur_v2_purchase_orders',
            'pur_v2_finance_reviews','pur_v2_ap_liabilities'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("Migration I02–I08 belum lengkap: {$table}");
        }
        if (!Schema::hasTable('pur_v2_disbursements')) {
            Schema::create('pur_v2_disbursements', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete()->unique();
                $t->foreignUlid('purchase_order_id')->constrained('pur_v2_purchase_orders')->restrictOnDelete()->unique();
                $t->string('source_key', 150)->unique();
                $t->string('company_code', 32);
                $t->char('currency', 3)->default('IDR');
                $t->decimal('amount', 20, 2);
                $t->ulid('funding_treasury_account_id');
                $t->string('bank_transfer_reference', 120);
                $t->date('transferred_on');
                $t->string('proof_storage_path', 400);
                $t->string('proof_original_name', 255);
                $t->string('proof_mime_type', 80);
                $t->unsignedBigInteger('proof_size_bytes');
                $t->char('proof_sha256', 64);
                $t->string('note', 1000)->nullable();
                $t->string('status', 24)->default('RELEASED');
                $t->ulid('released_by_user_id');
                $t->ulid('release_event_id')->unique();
                $t->timestamp('released_at');
                $t->timestamps();
                $t->index(['company_code','transferred_on'], 'pur_v2_disb_company_date_idx');
                $t->unique(['company_code','funding_treasury_account_id','bank_transfer_reference'], 'pur_v2_disb_bank_ref_uq');
            });
        }
    }

    public function down(): void
    {
        // Financial evidence must not be destroyed by routine migration rollback.
    }
};
