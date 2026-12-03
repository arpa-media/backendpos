<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['erp_ra_i20b_po_accrual_links', 'pur_v2_requests', 'pur_v2_disbursements',
            'finance_general_postings', 'finance_treasury_accounts'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException('I20-C prerequisite missing: '.$table);
            }
        }
        if (!Schema::hasTable('erp_ra_i20c_transfer_gp_links')) {
            Schema::create('erp_ra_i20c_transfer_gp_links', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code',16);
                $t->ulid('request_id')->unique();
                $t->ulid('purchase_order_id');
                $t->ulid('disbursement_id')->unique();
                $t->ulid('release_event_id')->unique();
                $t->ulid('general_posting_id')->unique();
                $t->ulid('treasury_account_id');
                $t->char('bank_reference_sha256',64);
                $t->char('proof_sha256',64);
                $t->string('leg_code',32);
                $t->char('source_fingerprint',64);
                $t->char('mapping_snapshot_sha256',64);
                $t->string('trigger_origin',32);
                $t->ulid('source_actor_user_id')->nullable();
                $t->timestamps();
                $t->unique(['company_code','treasury_account_id','bank_reference_sha256'], 'ra_i20c_bank_ref_uq');
                $t->index(['company_code','request_id'], 'ra_i20c_pt_request_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('I20-C ledger lineage must be preserved. Roll back code only.');
    }
};
