<?php

declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        foreach (['cogs_v10_i14_posting_preparations','cogs_v10_i14_preparation_events',
            'finance_cogs_postings','cogs_calculation_runs','finance_general_postings',
            'finance_general_posting_journals','finance_journal_entries','finance_journal_entry_lines',
            'finance_posting_templates','finance_chart_of_accounts','finance_outlet_company_mappings',
            'finance_cogs_account_mappings','access_portals','access_menus','permissions',
            'access_role_portal_permissions','access_role_menu_permissions'] as $name) {
            if (!Schema::hasTable($name)) throw new RuntimeException('I15 prerequisite missing: '.$name);
        }
        if (!Schema::hasTable('cogs_v10_i15_hpp_postings')) {
            Schema::create('cogs_v10_i15_hpp_postings', static function(Blueprint $t):void {
                $t->char('id',26)->primary();
                $t->char('preparation_id',26)->unique('i15_preparation_uq');
                $t->char('outlet_id',26);$t->date('business_date');$t->char('company_code',12);
                $t->string('status',20);$t->char('source_fingerprint',64);
                $t->char('idempotency_key',64)->unique('i15_key_uq');
                $t->string('source_key',150)->unique('i15_source_key_uq');
                $t->char('general_posting_id',26)->unique('i15_general_uq');
                $t->char('journal_entry_id',26)->unique('i15_journal_uq');
                $t->string('journal_no',80);$t->decimal('hpp_total',18,2);
                $t->char('posted_by_user_id',26)->nullable();$t->timestamp('posted_at')->nullable();
                $t->char('reversal_journal_entry_id',26)->nullable();$t->string('reversal_journal_no',80)->nullable();
                $t->char('reversed_by_user_id',26)->nullable();$t->timestamp('reversed_at')->nullable();
                $t->string('reversal_reason',500)->nullable();$t->timestamps();
                $t->unique(['outlet_id','business_date'],'i15_outlet_day_uq');
                $t->index(['company_code','business_date','status'],'i15_company_date_ix');
            });
        }
        if (!Schema::hasTable('cogs_v10_i15_posting_events')) {
            Schema::create('cogs_v10_i15_posting_events', static function(Blueprint $t):void {
                $t->char('id',26)->primary();$t->char('posting_id',26)->index('i15_posting_event_ix');
                $t->string('action',25);$t->char('actor_user_id',26)->nullable();
                $t->string('reason',500);$t->char('reversal_journal_entry_id',26)->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
        if (!Schema::hasTable('cogs_v10_i15_period_controls')) {
            Schema::create('cogs_v10_i15_period_controls', static function(Blueprint $t):void {
                $t->char('id',26)->primary();$t->char('company_code',12);$t->char('period_month',7);
                $t->string('status',15)->default('LOCKED');$t->unsignedInteger('revision')->default(1);
                $t->timestamps();$t->unique(['company_code','period_month'],'i15_company_month_uq');
            });
        }
        if (!Schema::hasTable('cogs_v10_i15_period_events')) {
            Schema::create('cogs_v10_i15_period_events',static function(Blueprint $t):void {
                $t->char('id',26)->primary();$t->char('company_code',12);$t->char('period_month',7);
                $t->string('before_status',15);$t->string('after_status',15);
                $t->string('reason',500);$t->string('actor_label',120);
                $t->timestamp('created_at')->nullable();
                $t->index(['company_code','period_month'],'i15_period_events_ix');
            });
        }
        foreach ([
            'cogs_v10_i15_hpp_postings'=>['id','preparation_id','outlet_id','business_date','company_code','status','source_fingerprint','idempotency_key','source_key','general_posting_id','journal_entry_id','hpp_total'],
            'cogs_v10_i15_posting_events'=>['id','posting_id','action','reason','created_at'],
            'cogs_v10_i15_period_controls'=>['id','company_code','period_month','status','revision'],
            'cogs_v10_i15_period_events'=>['id','company_code','period_month','before_status','after_status','actor_label'],
        ] as $table=>$fields) {
            if (!Schema::hasColumns($table,$fields)) throw new RuntimeException('I15 incompatible table schema: '.$table);
        }
        DB::transaction(static function():void {
            $portal=DB::table('access_portals')->where('code','hpp')->where('is_active',true)->first();
            if (!$portal) throw new RuntimeException('I15 missing Finance HPP portal');
            $now=now();
            foreach (['v10.hpp.posting.view','v10.hpp.posting.post','v10.hpp.posting.reverse'] as $permission) {
                if (!DB::table('permissions')->where('name',$permission)->where('guard_name','web')->exists()) {
                    DB::table('permissions')->insert(['name'=>$permission,'guard_name'=>'web','created_at'=>$now,'updated_at'=>$now]);
                }
            }
            $code='erp-v10-hpp-posting-gl';$path='/portal/hpp/posting';
            $menu=DB::table('access_menus')->where('code',$code)->first();
            if ($menu && ((string)$menu->portal_id!==(string)$portal->id ||
                (string)$menu->path!==$path ||
                (string)$menu->permission_view!=='v10.hpp.posting.view' ||
                (string)$menu->permission_create!=='v10.hpp.posting.post' ||
                (string)$menu->permission_update!=='v10.hpp.posting.reverse' ||
                !(bool)$menu->is_active)) throw new RuntimeException('I15 access menu collision; manual review.');
            if (!$menu) {
                if (DB::table('access_menus')->where('path',$path)->exists()) throw new RuntimeException('I15 path collision');
                DB::table('access_menus')->insert([
                    'id'=>(string)Str::ulid(),'portal_id'=>(string)$portal->id,'code'=>$code,
                    'name'=>'Posting HPP & GL','path'=>$path,'sort_order'=>50,
                    'permission_view'=>'v10.hpp.posting.view','permission_create'=>'v10.hpp.posting.post',
                    'permission_update'=>'v10.hpp.posting.reverse','permission_delete'=>null,
                    'is_active'=>true,'created_at'=>$now,'updated_at'=>$now,
                ]);
            }
        },3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void
    {
        // Retention-safe rollback: posted journals, audit and period controls are never dropped.
        // Use guarded code rollback; schema/data purge requires a separate approval and reconciliation.
    }
};
