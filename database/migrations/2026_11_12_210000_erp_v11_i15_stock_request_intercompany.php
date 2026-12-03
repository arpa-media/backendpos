<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        foreach(['finance_v11_company_coas','finance_v11_i10_coa_gl_bridges','finance_general_postings',
            'stk_requests','pur_purchase_orders','wh_v3_delivery_orders','wh_v3_goods_receipts',
            'wh_v3_outgoing_invoices','wh_v3_invoice_payments'] as $table)
            if(!Schema::hasTable($table))throw new RuntimeException('ERP V11 I15 requires '.$table);
        if(!Schema::hasTable('finance_v11_i15_account_maps'))Schema::create('finance_v11_i15_account_maps',function(Blueprint $t):void{
            $t->ulid('id')->primary();$t->char('mapping_key',64)->unique();
            $t->string('company_code',16);$t->char('outlet_id',26)->nullable();
            $t->string('role',48);$t->string('treasury_key',80)->default('');
            $t->char('v11_coa_id',26);$t->boolean('is_active')->default(true);
            $t->char('updated_by_user_id',26)->nullable();$t->timestamps();
            $t->index(['company_code','outlet_id','role','is_active'],'erp11i15_map_lookup');
        });
        if(!Schema::hasTable('finance_v11_i15_events'))Schema::create('finance_v11_i15_events',function(Blueprint $t):void{
            $t->ulid('id')->primary();$t->string('stage',40);$t->string('reference_id',80);
            $t->char('request_id',26);$t->char('invoice_id',26)->nullable();
            $t->string('company_code',16);$t->char('outlet_id',26)->nullable();$t->char('warehouse_id',26)->nullable();
            $t->string('status',24)->default('DRAFT');$t->decimal('amount',20,2);
            $t->date('business_date');$t->char('source_fingerprint',64);$t->json('source_snapshot');
            $t->char('general_posting_id',26)->nullable()->unique();
            $t->char('posted_journal_id',26)->nullable();$t->char('reversal_journal_id',26)->nullable();
            $t->text('review_reason');$t->char('created_by_user_id',26)->nullable();$t->timestamps();
            $t->unique(['stage','reference_id'],'erp11i15_event_stage_ref_uq');
            $t->index(['request_id','stage','status'],'erp11i15_request_stage_idx');
            $t->index(['invoice_id','stage','status'],'erp11i15_invoice_stage_idx');
            $t->index(['company_code','business_date','status'],'erp11i15_company_date_idx');
        });
    }
    public function down():void
    {
        foreach(['finance_v11_i15_events','finance_v11_i15_account_maps'] as $table)
            if(Schema::hasTable($table)&&DB::table($table)->exists())
                throw new RuntimeException('I15 has accounting records/mappings. Reverse posted journals and use an audited forward migration.');
        Schema::dropIfExists('finance_v11_i15_events');
        Schema::dropIfExists('finance_v11_i15_account_maps');
    }
};
