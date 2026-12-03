<?php

declare(strict_types=1);
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Expand-only Access Matrix registration. Never assign role/user grants. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['access_menus','access_portals','permissions'] as $t)
            if (!Schema::hasTable($t)) throw new RuntimeException("Missing $t");
        DB::transaction(static function (): void {
            if (Schema::hasTable('access_levels')
                && !DB::table('access_levels')->where('code','WAREHOUSE')->exists()) {
                $now = now();
                DB::table('access_levels')->insert([
                    'id'=>(string) Str::ulid(),'code'=>'WAREHOUSE','name'=>'Warehouse',
                    'description'=>'Executive approval Warehouse APB; no auto permission grants',
                    'is_active'=>true,'created_at'=>$now,'updated_at'=>$now,
                ]);
            }
            $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)->where('is_active',true)->first();
            if (!$portal) throw new RuntimeException('Purchasing V2 portal not registered');
            $menu = Catalog::menus()['pur-v2-request-warehouse'];
            $now = now();
            foreach (['permission_view','permission_create'] as $field) {
                $name = $menu[$field];
                if (!DB::table('permissions')->where('name',$name)->where('guard_name','web')->exists())
                    DB::table('permissions')->insert(['name'=>$name,'guard_name'=>'web','created_at'=>$now,'updated_at'=>$now]);
            }
            $existing = DB::table('access_menus')->where('code',$menu['code'])->first();
            if ($existing) {
                if ((string)$existing->portal_id !== (string)$portal->id
                    || (string)$existing->permission_view !== $menu['permission_view']
                    || (string)$existing->permission_create !== $menu['permission_create'])
                    throw new RuntimeException('Warehouse PRv2 menu collision');
                return;
            }
            DB::table('access_menus')->insert([
                'id'=>(string) Str::ulid(),'portal_id'=>$portal->id,'code'=>$menu['code'],'name'=>$menu['name'],
                'path'=>$menu['path'],'sort_order'=>$menu['sort_order'],
                'permission_view'=>$menu['permission_view'],'permission_create'=>$menu['permission_create'],
                'permission_update'=>$menu['permission_update'],'permission_delete'=>$menu['permission_delete'],
                'is_active'=>true,'created_at'=>$now,'updated_at'=>$now,
            ]);
        },3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void { /* grants are protected; no destructive rollback */ }
};
