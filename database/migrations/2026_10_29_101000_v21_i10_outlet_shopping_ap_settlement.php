<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Payment evidence and journals are append-only; no historical Finance rows are rewritten. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_po_finance_outbox', 'fnb_os_gr_finance_outbox',
            'fnb_os_purchase_orders', 'fnb_os_goods_receipts',
            'finance_general_postings', 'finance_journal_entries',
            'finance_chart_of_accounts', 'fnb_os_finance_audit_logs'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("V21-I10 memerlukan tabel {$table} dari V20/I07/I08.");
            }
        }
        if (Schema::hasTable('fnb_os_finance_payments')) return;

        Schema::create('fnb_os_finance_payments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('outlet_id', 36);
            $table->string('company_code', 12);
            $table->string('po_id', 36);
            $table->string('po_finance_outbox_id', 36);
            $table->string('ap_account_id', 36);
            $table->string('cash_bank_account_id', 36);
            $table->decimal('amount_idr', 20, 2);
            $table->date('payment_date');
            $table->string('payment_reference', 100);
            $table->string('client_request_key', 80);
            $table->string('proof_storage_path', 512);
            $table->string('proof_original_name', 200);
            $table->string('proof_mime', 100);
            $table->string('finance_general_posting_id', 36);
            $table->string('finance_journal_id', 36);
            $table->string('status', 20)->default('posted');
            $table->string('created_by_user_id', 36)->nullable();
            $table->string('reversed_by_user_id', 36)->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->timestamps();
            $table->unique(['outlet_id', 'client_request_key'], 'os_pay_idempotency_uq');
            $table->index(['outlet_id', 'po_id', 'status'], 'os_pay_po_status_idx');
            $table->index(['outlet_id', 'payment_date'], 'os_pay_date_idx');
            $table->unique('finance_general_posting_id', 'os_pay_gposting_uq');
            $table->unique('finance_journal_id', 'os_pay_journal_uq');
        });
    }

    public function down(): void
    {
        // Never drop payment proofs, settlement ledger references, or audit history implicitly.
    }
};
