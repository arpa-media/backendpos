<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_v11_company_coas','finance_v11_i10_coa_gl_bridges','finance_general_postings',
            'pur_v2_requests','pur_v2_purchase_orders','pur_v2_disbursements','pur_v2_realizations',
            'pur_v2_final_reviews','pur_v2_goods_receipts','pur_v2_finance_settlements',
            'pur_v2_reimbursements','pur_v2_reimbursement_documents','pur_v2_reimbursement_payouts'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("ERP V11 I14: prerequisite table missing: {$table}");
        }
        if (!Schema::hasTable('finance_v11_i14_account_maps')) Schema::create('finance_v11_i14_account_maps',function(Blueprint $t): void {
            $t->ulid('id')->primary(); $t->char('mapping_key',64)->unique();
            $t->string('company_code',16); $t->char('outlet_id',26)->nullable();
            $t->string('role',40); $t->string('treasury_account_id',80)->default('');
            $t->char('v11_coa_id',26); $t->boolean('is_active')->default(true);
            $t->char('updated_by_user_id',26)->nullable(); $t->timestamps();
            $t->index(['company_code','outlet_id','role','is_active'],'erp11_i14_map_lookup');
        });
        if (!Schema::hasTable('finance_v11_i14_events')) Schema::create('finance_v11_i14_events',function(Blueprint $t):void {
            $t->ulid('id')->primary();
            $t->char('request_id',26); $t->string('stage',32); // PO_COMMITMENT | ADVANCE | REALIZATION | REIMBURSE_AP | REIMBURSE_PAY
            $t->string('company_code',16); $t->char('outlet_id',26)->nullable();
            $t->string('status',24)->default('DRAFT');
            $t->char('general_posting_id',26)->nullable()->unique();
            $t->string('source_fingerprint',64); $t->decimal('amount',20,2);
            $t->date('business_date'); $t->string('bank_reference',160)->nullable();
            $t->json('source_snapshot'); $t->text('review_reason')->nullable();
            $t->timestamp('evidence_confirmed_at')->nullable(); $t->timestamp('legacy_checked_at')->nullable();
            $t->char('posted_journal_id',26)->nullable();
            $t->char('reversal_journal_id',26)->nullable();
            $t->char('created_by_user_id',26)->nullable(); $t->timestamps();
            $t->unique(['request_id','stage'],'erp11_i14_request_stage_uq');
            $t->index(['company_code','outlet_id','status'],'erp11_i14_company_state_idx');
            $t->index(['company_code','stage','bank_reference'],'erp11_i14_bank_ref_idx');
        });
    }
    public function down():void
    {
        foreach(['finance_v11_i14_events','finance_v11_i14_account_maps'] as $table) {
            if(Schema::hasTable($table)&&DB::table($table)->exists())
                throw new RuntimeException('I14 accounting evidence exists; reverse General Posting and perform audited data migration.');
        }
        Schema::dropIfExists('finance_v11_i14_events');
        Schema::dropIfExists('finance_v11_i14_account_maps');
    }
};
