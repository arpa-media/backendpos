<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        foreach (['access_user_types','access_roles','access_levels','access_portals','access_menus',
            'v17_chambers','v17_user_company_memberships','v17_user_company_chambers'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException("V17-I02 membutuhkan {$table}. Terapkan V17-I01 dahulu.");
            }
        }
        $backofficeType = DB::table('access_user_types')->where('code','BACKOFFICE')->value('id');
        if (!$backofficeType) { throw new RuntimeException('Access user type BACKOFFICE tidak ditemukan.'); }
        $now = now();
        foreach ([
            'OPERASIONAL' => ['Operasional','v17_chamber_operasional'],
            'HUMAN_RESOURCE' => ['Human Resource','v17_chamber_human_resource'],
            'FINANCE' => ['Finance','v17_chamber_finance'],
            'GENERAL_AFFAIR' => ['General Affair','v17_chamber_general_affair'],
            'PURCHASING' => ['Purchasing & Procurement','v17_chamber_purchasing'],
            'BRAND' => ['Brand','v17_chamber_brand'],
            'EXECUTIVE' => ['Executive','v17_chamber_executive'],
        ] as $code => [$name,$spatieName]) {
            // Respect pre-existing role mappings and never sync privileges to user accounts.
            if (!DB::table('access_roles')->where('code',$code)->exists()) {
                DB::table('access_roles')->insert([
                    'id'=>(string)Str::ulid(),'user_type_id'=>$backofficeType,'code'=>$code,
                    'name'=>$name,'description'=>'V17 chamber role; no default privileges',
                    'spatie_role_name'=>$spatieName,'is_active'=>true,'created_at'=>$now,'updated_at'=>$now,
                ]);
            }
            if (!DB::table('roles')->where('name',$spatieName)->where('guard_name','web')->exists()) {
                DB::table('roles')->insert(['name'=>$spatieName,'guard_name'=>'web','created_at'=>$now,'updated_at'=>$now]);
            }
        }
        if (!DB::table('access_levels')->where('code','EXECUTIVE')->exists()) {
            DB::table('access_levels')->insert([
                'id'=>(string)Str::ulid(),'code'=>'EXECUTIVE','name'=>'Executive',
                'description'=>'Executive level. Not a permission grant.','is_active'=>true,
                'created_at'=>$now,'updated_at'=>$now,
            ]);
        }
        // Distinct assignment and approval permission names. Approval is NOT enabled in I02.
        foreach (['v17.chamber_assignment.view','v17.chamber_assignment.update',
            'v17.chamber_approval.view','v17.chamber_approval.approve'] as $permission) {
            if (!DB::table('permissions')->where('name',$permission)->where('guard_name','web')->exists()) {
                DB::table('permissions')->insert(['name'=>$permission,'guard_name'=>'web','created_at'=>$now,'updated_at'=>$now]);
            }
        }
        // Register new affordances in the real Access Matrix; both start DENY.
        $hrPortal = DB::table('access_portals')->where('code','human-resource')->value('id');
        if (!$hrPortal) { throw new RuntimeException('Portal human-resource tidak tersedia.'); }
        foreach ([
            ['v17-chamber-assignment','Multi-PT & Chamber Assignment',
                '/user-management','v17.chamber_assignment.view','v17.chamber_assignment.update',980],
            ['v17-chamber-approval','Chamber Executive Approval (V17-I03)',
                '/user-management','v17.chamber_approval.view','v17.chamber_approval.approve',990],
        ] as [$code,$name,$path,$view,$update,$order]) {
            if (!DB::table('access_menus')->where('code',$code)->exists()) {
                DB::table('access_menus')->insert([
                    'id'=>(string)Str::ulid(),'portal_id'=>$hrPortal,'code'=>$code,'name'=>$name,
                    'path'=>$path,'sort_order'=>$order,'permission_view'=>$view,
                    'permission_create'=>null,'permission_update'=>$update,'permission_delete'=>null,
                    'is_active'=>true,'created_at'=>$now,'updated_at'=>$now,
                ]);
            }
        }
        if (!Schema::hasTable('v17_company_chamber_assignment_audits')) {
            Schema::create('v17_company_chamber_assignment_audits',function(Blueprint $table):void {
                $table->ulid('id')->primary();
                $table->foreignUlid('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignUlid('target_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('company_code',16);
                $table->json('before_state')->nullable();
                $table->json('after_state')->nullable();
                $table->timestamp('created_at');
                $table->index(['target_user_id','created_at'],'v17_assignment_audit_user_date_idx');
            });
        }
    }
    public function down(): void
    {
        // No destructive rollback of shared Access/Spatie roles, permissions or menus.
        // Keep assignment audit and catalogue intact to avoid accidental production data loss.
    }
};
