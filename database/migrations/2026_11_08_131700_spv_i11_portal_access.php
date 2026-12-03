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
        foreach (['access_portals', 'access_menus', 'access_roles',
            'access_role_portal_permissions', 'access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("SPV I11: {$table} belum tersedia.");
        }
        $now = now();
        $portal = DB::table('access_portals')->where('code', 'spv')->first();
        $portalId = (string)($portal->id ?? Str::ulid());
        DB::table('access_portals')->updateOrInsert(['id' => $portalId], [
            'code'=>'spv', 'name'=>'SPV', 'description'=>'Review operasional outlet khusus SPV',
            'sort_order'=>26, 'is_active'=>true,
            'created_at'=>$portal->created_at ?? $now, 'updated_at'=>$now,
        ]);
        $menus = [
            ['spv-i11-dashboard', 'Dashboard', '/spv/dashboard', 'spv.dashboard.view', 10],
            ['spv-i11-product-outlet', 'Product Outlet', '/spv/product-outlet', 'spv.product_outlet.view', 20],
        ];
        $guard = config('auth.defaults.guard', 'web');
        foreach ($menus as [$code,$name,$path,$permission,$sort]) {
            Permission::findOrCreate($permission, $guard);
            $old = DB::table('access_menus')->where('code', $code)->first();
            $menuId = (string)($old->id ?? Str::ulid());
            DB::table('access_menus')->updateOrInsert(['id' => $menuId], [
                'portal_id'=>$portalId, 'code'=>$code, 'name'=>$name, 'path'=>$path,
                'sort_order'=>$sort, 'permission_view'=>$permission,
                'permission_create'=>null, 'permission_update'=>null, 'permission_delete'=>null,
                'is_active'=>true, 'created_at'=>$old->created_at ?? $now, 'updated_at'=>$now,
            ]);
            foreach (DB::table('access_roles')->whereIn('code', ['ADMIN', 'SPV'])->pluck('id') as $roleId) {
                $oldGrant = DB::table('access_role_menu_permissions')->where('access_role_id',$roleId)
                    ->whereNull('access_level_id')->where('menu_id',$menuId)->first();
                if ($oldGrant) continue; // Never overwrite an existing Access Matrix decision.
                DB::table('access_role_menu_permissions')->insert([
                    'id'=>(string)Str::ulid(), 'access_role_id'=>$roleId, 'access_level_id'=>null,
                    'menu_id'=>$menuId, 'can_view'=>true, 'can_create'=>false,
                    'can_edit'=>false, 'can_delete'=>false, 'created_at'=>$now, 'updated_at'=>$now,
                ]);
            }
        }
        foreach (DB::table('access_roles')->whereIn('code', ['ADMIN', 'SPV'])->pluck('id') as $roleId) {
            $oldGrant = DB::table('access_role_portal_permissions')->where('access_role_id',$roleId)
                ->whereNull('access_level_id')->where('portal_id',$portalId)->first();
            if ($oldGrant) continue;
            DB::table('access_role_portal_permissions')->insert([
                'id'=>(string)Str::ulid(), 'access_role_id'=>$roleId, 'access_level_id'=>null,
                'portal_id'=>$portalId, 'can_view'=>true, 'created_at'=>$now, 'updated_at'=>$now,
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void { /* Preserve Access Matrix edits and audit history. */ }
};
