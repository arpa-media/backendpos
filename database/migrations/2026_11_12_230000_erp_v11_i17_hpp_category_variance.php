<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        foreach (['finance_v11_company_coas','finance_v11_i10_coa_gl_bridges','finance_general_postings',
            'finance_v11_i11_sales_recon_links','cogs_calculation_runs','cogs_stock_variances',
            'stk_inventory_movements','finance_cogs_postings'] as $name) {
            if (!Schema::hasTable($name)) throw new RuntimeException('I17 requires '.$name.'; apply I08–I16 first.');
        }
        if (!Schema::hasTable('finance_v11_i17_maps')) {
            Schema::create('finance_v11_i17_maps',function(Blueprint $t):void{
                $t->ulid('id')->primary();$t->char('mapping_key',64)->unique('i17_maps_key_uq');
                $t->string('company_code',12);$t->string('outlet_id',36);$t->string('role',32);
                $t->string('v11_coa_id',36);$t->boolean('is_active')->default(true);
                $t->string('updated_by_user_id',36)->nullable();$t->timestamps();
                $t->index(['company_code','outlet_id','role'],'i17_maps_scope_idx');
            });
        }
        if (!Schema::hasTable('finance_v11_i17_events')) {
            Schema::create('finance_v11_i17_events',function(Blueprint $t):void{
                $t->ulid('id')->primary();$t->string('source_type',24);$t->string('reference_id',80);
                $t->string('company_code',12);$t->string('outlet_id',36);$t->date('business_date');
                $t->string('marking',16)->default('UNMARKING');$t->string('status',24)->default('DRAFT');
                $t->char('source_fingerprint',64);$t->json('source_snapshot');
                $t->string('general_posting_id',36)->nullable()->unique('i17_gp_uq');
                $t->string('posted_journal_id',36)->nullable();$t->string('reversal_journal_id',36)->nullable();
                $t->text('review_reason');$t->string('created_by_user_id',36)->nullable();$t->timestamps();
                $t->unique(['source_type','reference_id'],'i17_unique_source');
                $t->index(['company_code','outlet_id','business_date'],'i17_company_date_idx');
                $t->index(['outlet_id','source_type','status','business_date'],'i17_overlap_guard_idx');
            });
        }
    }
    public function down():void
    {
        throw new RuntimeException('I17 accounting audit and mapping must not be dropped automatically.');
    }
};
