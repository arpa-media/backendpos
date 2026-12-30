<?php

namespace App\Services\HumanResource;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class HrRegionSchema
{
    /** Read-only preflight, no creating/altering/granting here. */
    public function inspect(): array
    {
        $errors=[];$warnings=[];
        foreach([
            'outlets'=>['id','code','name','type','is_active'],
            'access_portals'=>['id','code','is_active'],
            'access_menus'=>['id','code','portal_id','name','path','sort_order','permission_view','permission_create','permission_update','permission_delete','is_active'],
            'access_role_menu_permissions'=>['menu_id','access_role_id','access_level_id','can_view','can_create','can_edit','can_delete'],
            'permissions'=>['name','guard_name'],
        ] as $table=>$cols)if(!Schema::hasTable($table)||!Schema::hasColumns($table,$cols))$errors[]='Missing prerequisite '.$table;
        if($errors!==[])return ['status'=>'SAFE_STOP_PREREQUISITES','errors'=>$errors,'warnings'=>$warnings];

        $portal=DB::table('access_portals')->where('code','human-resource')->first();
        if(!$portal)$errors[]='Human Resource portal missing';
        elseif(!$portal->is_active)$warnings[]='Human Resource portal inactive; existing visibility preserved';
        foreach(Schema::getTables() as $t){
            $name=(string)($t['name']??'');
            if(in_array(strtolower($name),['regions','hr_region','hr_wilayah','wilayah','outlet_regions','master_regions','master_wilayah'],true))
                $errors[]='Possible existing region master: '.$name.'; review before creating a second master';
            if(strtolower($name)==='hr_regions'&&$name!=='hr_regions')$errors[]='Existing differently-cased region table: '.$name;
        }
        foreach(['region','region_name','wilayah','wilayah_id','wilayah_name'] as $column)
            if(Schema::hasColumn('outlets',$column))$errors[]='Possible legacy region column outlets.'.$column.'; review mapping first';

        $table=Schema::hasTable(HrRegionService::TABLE);
        $column=Schema::hasColumn('outlets','region_id');
        if($column&&!$table)$errors[]='outlets.region_id exists without canonical hr_regions';
        if($table){
            if(!Schema::hasColumns(HrRegionService::TABLE,['id','name','name_key','is_active','created_at','updated_at']))$errors[]='Existing hr_regions schema incompatible';
            else{
                if(!$this->hasIndex(HrRegionService::TABLE,'name_key',true))$errors[]='Existing hr_regions.name_key missing unique index';
                if(!$this->hasIndex(HrRegionService::TABLE,'id',true))$errors[]='Existing hr_regions.id missing unique/primary index';
                foreach(DB::table(HrRegionService::TABLE)->get(['id','name','name_key']) as $row){
                    if(strlen((string)$row->id)!==26||trim((string)$row->name)!==(string)$row->name
                        ||(string)$row->name_key!==HrRegionService::nameKey((string)$row->name)
                        ||$row->name_key===HrRegionService::nameKey(HrRegionService::UNASSIGNED)){
                        $errors[]='Existing region has invalid canonical identity/name key';break;
                    }
                }
            }
        }
        $orphanCount=0;$fk=false;
        if($column){
            $meta=collect(Schema::getColumns('outlets'))->firstWhere('name','region_id');
            if(!$meta||!($meta['nullable']??false))$errors[]='outlets.region_id must remain nullable';
            if(DB::connection()->getDriverName()==='mysql' && !preg_match('/^char\(26\)$/i',(string)($meta['type']??'')))$errors[]='outlets.region_id must be CHAR(26)';
            foreach(Schema::getForeignKeys('outlets') as $key){
                if(!in_array('region_id',$key['columns']??[],true))continue;
                if(($key['columns']??[])!==['region_id']||strtolower((string)($key['foreign_table']??''))!==HrRegionService::TABLE
                    ||($key['foreign_columns']??[])!==['id']||strtolower((string)($key['on_delete']??''))==='cascade'){
                    $errors[]='Existing outlets.region_id foreign key conflicts with canonical region';
                }else $fk=true;
            }
            if($table&&Schema::hasColumn(HrRegionService::TABLE,'id')){
                $orphanCount=DB::table('outlets as o')->leftJoin(HrRegionService::TABLE.' as r','r.id','=','o.region_id')
                    ->whereNotNull('o.region_id')->whereNull('r.id')->count();
                if($orphanCount>0)$errors[]='Existing orphan region references: '.$orphanCount;
            }
        }

        $menus=DB::table('access_menus')->where(function($q){
            $q->where('code',HrRegionService::MENU)->orWhere('path',HrRegionService::PATH);
            foreach(HrRegionService::PERMISSIONS as $field=>$permission)$q->orWhere($field,$permission);
        })->get();
        $menu=$menus->firstWhere('code',HrRegionService::MENU);
        if($menus->count()>($menu?1:0))$errors[]='Region path or permission already mapped to a different menu';
        if($menu){
            if(!$portal||(string)$menu->portal_id!==(string)$portal->id||$menu->path!==HrRegionService::PATH)$errors[]='Existing region menu portal/path conflict';
            foreach(HrRegionService::PERMISSIONS as $field=>$permission)if($menu->{$field}!==$permission)$errors[]='Existing region menu permission conflict: '.$field;
            if(!$menu->is_active)$warnings[]='Existing region menu disabled; migration preserves it';
        }
        $guard=(string)config('auth.defaults.guard','web');
        $permissionCount=DB::table('permissions')->where('guard_name',$guard)->whereIn('name',array_values(HrRegionService::PERMISSIONS))->count();
        $matrixRows=$menu?DB::table('access_role_menu_permissions')->where('menu_id',$menu->id)->count():0;
        $ready=$table&&$column&&$menu&&$permissionCount===4&&$this->hasIndex('outlets','region_id');
        if($ready&&!$fk)$warnings[]='No region foreign key; verify engine/collation compatibility. Application validation still enforced.';
        if($ready&&$matrixRows===0)$warnings[]='No role/level matrix grants yet; configure User Management (no auto grants).';
        return ['status'=>$errors!==[]?'SAFE_STOP_CONFLICT':($ready?'SCHEMA_CATALOG_READY_UAT_PENDING':'READY_FOR_I04_MIGRATION'),
            'errors'=>$errors,'warnings'=>$warnings,'region_table'=>$table,'outlet_region_column'=>$column,
            'region_foreign_key'=>$fk,'orphan_references'=>$orphanCount,'menu_registered'=>(bool)$menu,
            'menu_active'=>$menu?(bool)$menu->is_active:null,'spatie_permissions_registered'=>$permissionCount,
            'matrix_rows'=>$matrixRows,'guard'=>$guard];
    }

    public function hasIndex(string $table,string $column,bool $unique=false): bool
    {
        foreach(Schema::getIndexes($table) as $index){
            $columns=$index['columns']??[];
            if($unique){if($columns===[$column]&&(($index['unique']??false)||($index['primary']??false)))return true;}
            elseif(($columns[0]??null)===$column)return true;
        }
        return false;
    }

    /** The application's write validation is mandatory everywhere; FK is added
     * only if compatible with the installed MySQL/MariaDB storage engines. */
    public function canAddForeignKey(): bool
    {
        if(!in_array(DB::connection()->getDriverName(),['mysql','mariadb'],true))return false;
        $db=DB::connection()->getDatabaseName();
        $engines=DB::table('information_schema.TABLES')->where('TABLE_SCHEMA',$db)
            ->whereIn('TABLE_NAME',['outlets',HrRegionService::TABLE])->pluck('ENGINE','TABLE_NAME');
        if(strtolower((string)($engines['outlets']??''))!=='innodb'||strtolower((string)($engines[HrRegionService::TABLE]??''))!=='innodb')return false;
        $a=DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA',$db)->where('TABLE_NAME','outlets')->where('COLUMN_NAME','region_id')->first();
        $b=DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA',$db)->where('TABLE_NAME',HrRegionService::TABLE)->where('COLUMN_NAME','id')->first();
        return $a&&$b && $a->COLUMN_TYPE===$b->COLUMN_TYPE && $a->COLLATION_NAME===$b->COLLATION_NAME && $a->CHARACTER_SET_NAME===$b->CHARACTER_SET_NAME;
    }
}
