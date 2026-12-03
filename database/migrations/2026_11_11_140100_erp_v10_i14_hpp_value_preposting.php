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
        foreach (['access_portals','access_menus','permissions','access_role_portal_permissions',
          'access_role_menu_permissions','cogs_v10_i08_spoil_evidences','finance_cogs_postings',
          'finance_outlet_company_mappings','finance_cogs_account_mappings','finance_chart_of_accounts'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I14 missing prerequisite table: '.$table);
        }
        if (!Schema::hasTable('cogs_v10_i14_posting_preparations')) {
            Schema::create('cogs_v10_i14_posting_preparations', static function(Blueprint $t): void {
                $t->char('id',26)->primary();
                $t->char('company_code',12);$t->char('outlet_id',26);$t->date('business_date');
                $t->string('status',20)->default('PREPARED');
                $t->char('source_fingerprint',64);$t->char('idempotency_key',64)->unique('i14_preparation_idempotency_uq');
                $t->char('snapshot_sha256',64);$t->longText('snapshot_json');
                $t->char('prepared_by_user_id',26)->nullable();$t->timestamps();
                $t->unique(['outlet_id','business_date'],'i14_preparation_outlet_date_uq');
                $t->index(['company_code','business_date'],'i14_preparation_company_date_ix');
            });
        }
        if (!Schema::hasTable('cogs_v10_i14_preparation_events')) {
            Schema::create('cogs_v10_i14_preparation_events', static function(Blueprint $t): void {
                $t->char('id',26)->primary();$t->char('preparation_id',26)->index('i14_event_prepare_ix');
                $t->string('action',32);$t->char('actor_user_id',26)->nullable();
                $t->char('source_fingerprint',64);$t->timestamp('created_at')->nullable();
            });
        }
        foreach ([
            'cogs_v10_i14_posting_preparations'=>['id','company_code','outlet_id','business_date','status','source_fingerprint','idempotency_key','snapshot_sha256','snapshot_json'],
            'cogs_v10_i14_preparation_events'=>['id','preparation_id','action','actor_user_id','source_fingerprint','created_at'],
        ] as $table=>$columns) {
            if (!Schema::hasColumns($table,$columns)) throw new RuntimeException('I14 existing table incompatible: '.$table);
        }
        DB::transaction(static function(): void {
            $portal=DB::table('access_portals')->where('code','hpp')->where('is_active',true)->first();
            if (!$portal) throw new RuntimeException('I14 Finance HPP portal missing.');
            $now=now();
            foreach (['v10.hpp.value.view','v10.hpp.value.prepare'] as $permission) {
                if (!DB::table('permissions')->where('name',$permission)->where('guard_name','web')->exists()) {
                    DB::table('permissions')->insert(['name'=>$permission,'guard_name'=>'web',
                        'created_at'=>$now,'updated_at'=>$now]);
                }
            }
            $code='erp-v10-hpp-value-preposting';$path='/portal/hpp/value';
            $menu=DB::table('access_menus')->where('code',$code)->first();
            if ($menu && ((string)$menu->portal_id !== (string)$portal->id ||
                (string)$menu->path !== $path ||
                (string)$menu->permission_view !== 'v10.hpp.value.view' ||
                (string)$menu->permission_create !== 'v10.hpp.value.prepare' ||
                !(bool)$menu->is_active)) throw new RuntimeException('I14 Access Matrix collision, no overwrite.');
            if (!$menu) {
                if (DB::table('access_menus')->where('path',$path)->exists())
                    throw new RuntimeException('I14 URL path already owned.');
                DB::table('access_menus')->insert([
                    'id'=>(string)Str::ulid(),'portal_id'=>(string)$portal->id,'code'=>$code,
                    'name'=>'Nilai HPP','path'=>$path,'sort_order'=>40,
                    'permission_view'=>'v10.hpp.value.view',
                    'permission_create'=>'v10.hpp.value.prepare',
                    'permission_update'=>null,'permission_delete'=>null,'is_active'=>true,
                    'created_at'=>$now,'updated_at'=>$now,
                ]);
            }
        },3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void
    {
        // Fail-safe production policy: do not drop snapshots, audit, grants or permission data.
        // Use guarded code rollback. Schema cleanup requires separately approved retention procedure.
    }
};
