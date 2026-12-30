<?php

use App\Services\HumanResource\HrRegionSchema;
use App\Services\HumanResource\HrRegionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $schema=app(HrRegionSchema::class);
        $check=$schema->inspect();
        if(str_starts_with($check['status'],'SAFE_STOP'))throw new RuntimeException('I04 preflight: '.implode('; ',$check['errors']));
        if(!Schema::hasTable(HrRegionService::TABLE)){
            Schema::create(HrRegionService::TABLE,function(Blueprint $t){
                $t->ulid('id')->primary();
                $t->string('name',120);
                $t->string('name_key',120)->unique('hr_regions_name_key_uq');
                $t->boolean('is_active')->default(true);
                $t->timestamps();
            });
        }
        if(!Schema::hasColumn('outlets','region_id')){
            Schema::table('outlets',function(Blueprint $t){$t->ulid('region_id')->nullable();});
        }
        if(!$schema->hasIndex('outlets','region_id')){
            Schema::table('outlets',function(Blueprint $t){$t->index('region_id','outlets_hr_region_idx');});
        }
        if(!($check['region_foreign_key']??false)&&$schema->canAddForeignKey()){
            Schema::table('outlets',function(Blueprint $t){
                $t->foreign('region_id','outlets_hr_region_fk')->references('id')->on(HrRegionService::TABLE)->restrictOnDelete();
            });
        }
        DB::transaction(function(){
            $guard=(string)config('auth.defaults.guard','web');
            foreach(HrRegionService::PERMISSIONS as $permission)Permission::findOrCreate($permission,$guard);
            $portal=DB::table('access_portals')->where('code','human-resource')->first();
            if(!$portal)throw new RuntimeException('I04 Human Resource portal missing.');
            if(!DB::table('access_menus')->where('code',HrRegionService::MENU)->exists()){
                $row=[
                    'id'=>(string)Str::ulid(),'portal_id'=>$portal->id,'code'=>HrRegionService::MENU,
                    'name'=>'Data Wilayah','path'=>HrRegionService::PATH,'sort_order'=>122,'is_active'=>true,
                ]+HrRegionService::PERMISSIONS;
                if(Schema::hasColumn('access_menus','created_at'))$row['created_at']=now();
                if(Schema::hasColumn('access_menus','updated_at'))$row['updated_at']=now();
                DB::table('access_menus')->insert($row);
            }
            // Deliberately no role grants: only User Management / Access Matrix
            // may decide who gets view/create/update/delete. Existing matrix
            // rows (including explicit denies) are never overwritten.
        },3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Preserve all region names, outlet references, permissions and matrix
        // customizations. No destructive rollback of master data.
    }
};
