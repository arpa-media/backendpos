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
        foreach (['access_portals','access_menus','access_roles','access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("I10 membutuhkan {$table} dari Access Matrix SPV.");
        }
        $portal = DB::table('access_portals')->where('code','spv')->first();
        if (!$portal) throw new RuntimeException('I10 memerlukan portal SPV I11.');
        $now = now();
        $menus = [
            ['spv-i10-schedule','Jadwal Kerja','/spv/hr-schedule','spv.hr_schedule.view','spv.hr_schedule.create',70],
            ['spv-i10-late','Data Terlambat','/spv/hr-late','spv.hr_late.view',null,80],
            ['spv-i10-punishment','Pelanggaran dan Surat Peringatan','/spv/hr-punishment','spv.hr_punishment.view','spv.hr_punishment.create',90],
        ];
        $guard = config('auth.defaults.guard','web');
        foreach ($menus as [$code,$name,$path,$view,$create,$order]) {
            Permission::findOrCreate($view,$guard);
            if ($create !== null) Permission::findOrCreate($create,$guard);
            $old = DB::table('access_menus')->where('code',$code)->first();
            $menuId = (string)($old->id ?? Str::ulid());
            DB::table('access_menus')->updateOrInsert(['id'=>$menuId],[
                'portal_id'=>$portal->id,'code'=>$code,'name'=>$name,'path'=>$path,'sort_order'=>$order,
                'permission_view'=>$view,'permission_create'=>$create,'permission_update'=>null,'permission_delete'=>null,
                'is_active'=>true,'created_at'=>$old->created_at ?? $now,'updated_at'=>$now,
            ]);
            foreach (DB::table('access_roles')->whereIn('code',['ADMIN','EXECUTIVE','SPV'])->pluck('id') as $roleId) {
                $present = DB::table('access_role_menu_permissions')->where('access_role_id',$roleId)
                    ->whereNull('access_level_id')->where('menu_id',$menuId)->exists();
                if ($present) continue; // Never overwrite an explicit existing Access Matrix decision.
                DB::table('access_role_menu_permissions')->insert([
                    'id'=>(string)Str::ulid(),'access_role_id'=>$roleId,'access_level_id'=>null,
                    'menu_id'=>$menuId,'can_view'=>true,'can_create'=>false,'can_edit'=>false,'can_delete'=>false,
                    'created_at'=>$now,'updated_at'=>$now,
                ]);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // User Access Matrix decisions are retained on rollback. Remove only I10 menu registrations
        // after a manual decision; auto-deleting these records would destroy permission history.
    }
};
