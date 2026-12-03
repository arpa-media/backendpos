<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals','access_menus','access_roles','access_role_menu_permissions','access_role_portal_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("I12 membutuhkan tabel {$table}.");
        }
        $portal = DB::table('access_portals')->where('code','spv')->first();
        if (!$portal) throw new RuntimeException('I12 memerlukan migrasi SPV I11 (portal SPV).');
        $now = now();
        // I11 provides ADMIN and SPV portal defaults; Executive is also an authorized
        // overview role, but never overwrite an explicit portal denial.
        foreach (DB::table('access_roles')->where('code', 'EXECUTIVE')->pluck('id') as $roleId) {
            $exists = DB::table('access_role_portal_permissions')->where('access_role_id', $roleId)
                ->whereNull('access_level_id')->where('portal_id', $portal->id)->exists();
            if (!$exists) DB::table('access_role_portal_permissions')->insert([
                'id'=>(string) Str::ulid(),'access_role_id'=>$roleId,'access_level_id'=>null,
                'portal_id'=>$portal->id,'can_view'=>true,'created_at'=>$now,'updated_at'=>$now,
            ]);
        }
        $menus = [
            ['spv-i12-cashier-report','Cashier Report','/spv/cashier-report','spv.cashier_report.view',30],
            ['spv-i12-overhandle','Overhandle Report','/spv/overhandle','spv.overhandle.view',40],
            ['spv-i12-petty-cash','Petty Cash','/spv/petty-cash','spv.petty_cash.view',50],
            ['spv-i12-kpi-squad','KPI Squad','/spv/kpi-squad','spv.kpi_squad.view',60],
        ];
        foreach ($menus as [$code,$name,$path,$permission,$sort]) {
            Permission::findOrCreate($permission, config('auth.defaults.guard','web'));
            $old = DB::table('access_menus')->where('code',$code)->first();
            $id = (string) ($old->id ?? Str::ulid());
            DB::table('access_menus')->updateOrInsert(['id'=>$id], [
                'portal_id'=>$portal->id,'code'=>$code,'name'=>$name,'path'=>$path,
                'sort_order'=>$sort,'permission_view'=>$permission,'permission_create'=>null,
                'permission_update'=>null,'permission_delete'=>null,'is_active'=>true,
                'created_at'=>$old->created_at ?? $now,'updated_at'=>$now,
            ]);
            foreach (DB::table('access_roles')->whereIn('code',['ADMIN','EXECUTIVE','SPV'])->pluck('id') as $roleId) {
                $present = DB::table('access_role_menu_permissions')->where('access_role_id',$roleId)
                    ->whereNull('access_level_id')->where('menu_id',$id)->exists();
                if ($present) continue; // Preserve explicit Access Matrix grants/revocations.
                DB::table('access_role_menu_permissions')->insert([
                    'id'=>(string) Str::ulid(),'access_role_id'=>$roleId,'access_level_id'=>null,
                    'menu_id'=>$id,'can_view'=>true,'can_create'=>false,'can_edit'=>false,
                    'can_delete'=>false,'created_at'=>$now,'updated_at'=>$now,
                ]);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void { /* Preserve user Access Matrix decisions. */ }
};
