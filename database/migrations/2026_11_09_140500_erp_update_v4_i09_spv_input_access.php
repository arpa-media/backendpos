<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('access_menus')) {
            throw new RuntimeException('I09 memerlukan Access Matrix SPV I11/I12.');
        }
        $guard = config('auth.defaults.guard', 'web');
        foreach ([
            'spv-i12-overhandle' => 'spv.overhandle.create',
            'spv-i12-petty-cash' => 'spv.petty_cash.create',
        ] as $code => $permission) {
            Permission::findOrCreate($permission, $guard);
            $menu = DB::table('access_menus')->where('code',$code)->first();
            if (!$menu) throw new RuntimeException("Menu {$code} belum terdaftar. Jalankan migrasi SPV I12.");
            DB::table('access_menus')->where('id',$menu->id)->update([
                'permission_create'=>$permission,'updated_at'=>now(),
            ]);
            // Do not auto-change existing can_create=false: explicit Access Matrix DENY wins.
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void
    {
        // Remove only I09 permission mapping. Never alter user grants/access decisions.
        foreach (['spv-i12-overhandle'=>'spv.overhandle.create','spv-i12-petty-cash'=>'spv.petty_cash.create'] as $code=>$permission) {
            DB::table('access_menus')->where('code',$code)->where('permission_create',$permission)
                ->update(['permission_create'=>null,'updated_at'=>now()]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
