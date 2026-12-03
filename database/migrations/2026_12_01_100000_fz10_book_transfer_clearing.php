<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_treasury_transactions', 'finance_general_postings',
            'finance_treasury_accounts', 'finance_v11_company_coas', 'users'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException('FZ10 prerequisite missing: '.$table);
        }
        if (! Schema::hasTable('finance_fz10_book_transfer_clearing_maps')) {
            Schema::create('finance_fz10_book_transfer_clearing_maps', function (Blueprint $t): void {
                $t->string('company_code', 16)->primary();
                $t->char('clearing_coa_id', 26);
                $t->char('updated_by_user_id', 26)->nullable();
                $t->timestamps();
                $t->foreign('clearing_coa_id', 'fz10_map_coa_fk')->references('id')
                    ->on('finance_v11_company_coas')->restrictOnDelete();
            });
        }
        if (! Schema::hasTable('finance_fz10_book_transfer_map_audits')) {
            Schema::create('finance_fz10_book_transfer_map_audits', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16)->index();
                $t->char('old_coa_id', 26)->nullable();
                $t->char('new_coa_id', 26);
                $t->char('actor_user_id', 26)->nullable();
                $t->timestamp('created_at')->useCurrent();
            });
        }
        if (! Schema::hasTable('finance_fz10_book_transfer_evidence')) {
            Schema::create('finance_fz10_book_transfer_evidence', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('treasury_transaction_id', 26)->unique('fz10_evidence_tx_unique');
                $t->char('general_posting_id', 26)->unique('fz10_evidence_gp_unique');
                $t->string('company_code', 16);
                $t->char('pair_id', 26)->unique('fz10_pair_unique');
                $t->string('bank_reference', 140);
                $t->char('from_bank_coa_id', 26);
                $t->char('to_bank_coa_id', 26);
                $t->char('clearing_coa_id', 26);
                $t->decimal('amount', 18, 2);
                $t->char('snapshot_sha256', 64);
                $t->string('evidence_path', 320);
                $t->char('evidence_sha256', 64);
                $t->char('created_by_user_id', 26)->nullable();
                $t->timestamps();
                $t->index(['company_code', 'bank_reference'], 'fz10_bank_ref_lookup');
                $t->foreign('treasury_transaction_id', 'fz10_evidence_treasury_fk')
                    ->references('id')->on('finance_treasury_transactions')->restrictOnDelete();
                $t->foreign('general_posting_id', 'fz10_evidence_gp_fk')
                    ->references('id')->on('finance_general_postings')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        // Bank proof and accounting pairing are audit artifacts, never silently deleted.
        throw new RuntimeException('FZ10 audit history is forward-only. Restore with an approved finance recovery plan.');
    }
};
