<?php

namespace App\Services\HumanResource;

use App\Services\Security\ErpFixBugV1I01Hf02MatrixWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Only explicit maintenance may repair the canonical menu/permission catalog.
 * Never merge grants, alter other menus, or update region/outlet master data.
 */
final class FixPos3I03RegionCatalog
{
    private const FIELDS = ['id','portal_id','code','name','path','sort_order','is_active',
        'permission_view','permission_create','permission_update','permission_delete'];
    private const MATRIX_FIELDS = ['id','access_role_id','access_level_id','menu_id','can_view','can_create','can_edit','can_delete'];

    public static function isRegionCandidate(array $row, string $hrPortalId): bool
    {
        $path = strtolower(trim((string) ($row['path'] ?? '')));
        $path = rtrim(preg_replace('~/+~', '/', $path), '/');
        $paths = [
            HrRegionService::PATH, '/human-resource/data-master/region', '/human-resource/data-master/regions',
            '/human-resource/data-wilayah', '/human-resource/wilayah', '/portal/human-resource/data-master/wilayah',
        ];
        if (strtolower(trim((string) ($row['code'] ?? ''))) === HrRegionService::MENU || in_array($path, $paths, true)) return true;
        foreach (array_keys(HrRegionService::PERMISSIONS) as $field) {
            if (in_array(strtolower(trim((string) ($row[$field] ?? ''))), HrRegionService::PERMISSIONS, true)) return true;
        }
        return strtolower(trim((string) ($row['name'] ?? ''))) === 'data wilayah'
            && ((string) ($row['portal_id'] ?? '') === $hrPortalId || str_starts_with($path, '/human-resource/'));
    }

    public static function fingerprint(array $plan): string
    {
        return hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function plan(bool $lock = false): array
    {
        foreach ([
            'access_menus' => self::FIELDS,
            'access_portals' => ['id','code','is_active'],
            'access_role_menu_permissions' => self::MATRIX_FIELDS,
            'permissions' => ['id','name','guard_name'],
            'roles' => ['id'],
        ] as $table => $fields) {
            if (!Schema::hasTable($table) || !Schema::hasColumns($table, $fields)) {
                return ['status'=>'SAFE_STOP_SCHEMA','table'=>$table];
            }
        }
        if (config('permission.table_names.permissions','permissions') !== 'permissions'
            || config('permission.teams',false) || !array_key_exists('web',(array)config('auth.guards',[]))) {
            return ['status'=>'SAFE_STOP_SPATIE_CONTRACT'];
        }
        $portalQuery = DB::table('access_portals')->where('code','human-resource')->orderBy('id');
        if ($lock) $portalQuery->lockForUpdate();
        $portals = $portalQuery->get(['id','code','is_active']);
        if ($portals->count() !== 1 || (string)$portals->first()->code !== 'human-resource' || !(bool)$portals->first()->is_active) {
            return ['status'=>'SAFE_STOP_HR_PORTAL_MISSING_OR_DISABLED'];
        }
        $portalId = (string) $portals->first()->id;
        // Catalog is small and all rows must be checked for conflicting path,
        // code or permission mappings including inactive menus.
        $menusQuery = DB::table('access_menus')->orderBy('id');
        if ($lock) $menusQuery->lockForUpdate();
        $candidates = $menusQuery->get(self::FIELDS)->map(fn($row)=>(array)$row)
            ->filter(fn($row)=>self::isRegionCandidate($row,$portalId))->values()->all();
        $canonical = array_values(array_filter($candidates,fn($row)=>$row['code']===HrRegionService::MENU));

        // A noncanonical row may have a different business meaning. Do not
        // adopt/merge its grants or disable it automatically.
        if (count($candidates) !== count($canonical) || count($canonical)>1) {
            return ['status'=>'SAFE_STOP_DUPLICATE_OR_ALIAS','candidates'=>$candidates,
                'note'=>'Review menu IDs and role/level grants manually. No automatic merge/disable.'];
        }
        $row = $canonical[0] ?? null;
        $desired = ['portal_id'=>$portalId,'name'=>'Data Wilayah','path'=>HrRegionService::PATH] + HrRegionService::PERMISSIONS;
        $changes = [];
        if ($row) {
            foreach ($desired as $key=>$value) {
                if ((string)($row[$key]??'') !== (string)$value) $changes[$key]=$value;
            }
        }
        $matrix = [];
        if ($row) {
            $mq = DB::table('access_role_menu_permissions')->where('menu_id',$row['id'])->orderBy('id');
            if ($lock) $mq->lockForUpdate();
            $matrix = $mq->get(self::MATRIX_FIELDS)->map(fn($m)=>(array)$m)->all();
        }
        $pq = DB::table('permissions')->where('guard_name','web')->whereIn('name',array_values(HrRegionService::PERMISSIONS))->orderBy('name')->orderBy('id');
        if ($lock) $pq->lockForUpdate();
        $permissions = $pq->get(['id','name','guard_name'])->map(fn($v)=>(array)$v)->all();
        foreach ($permissions as $permission) {
            if ($permission['guard_name'] !== 'web' || !in_array($permission['name'],HrRegionService::PERMISSIONS,true)) {
                return ['status'=>'SAFE_STOP_WEB_PERMISSION_CASE_CONFLICT'];
            }
        }
        $missing = array_values(array_diff(array_values(HrRegionService::PERMISSIONS),array_column($permissions,'name')));
        if (count($permissions) !== count(array_unique(array_column($permissions,'name')))) {
            return ['status'=>'SAFE_STOP_DUPLICATE_WEB_PERMISSION'];
        }
        $needsWrite = $row===null || $changes!==[] || $missing!==[];
        return [
            'status'=>$needsWrite?'READY_TO_APPLY':($row && !(bool)$row['is_active']?'CATALOG_DISABLED_REVIEW':'CATALOG_READY'),
            'portal_id'=>$portalId, 'current_menu'=>$row,
            'menu_action'=>$row===null?'INSERT':($changes===[]?'NONE':'UPDATE_SAME_ID'),
            'menu_changes'=>$row===null?($desired+['code'=>HrRegionService::MENU,'sort_order'=>122,'is_active'=>true]):$changes,
            'missing_web_permissions'=>$missing,
            'web_permission_state_sha256'=>self::fingerprint($permissions),
            'matrix_rows'=>count($matrix),
            'matrix_view_on_rows'=>count(array_filter($matrix,fn($m)=>(bool)$m['can_view'])),
            'matrix_view_off_rows'=>count(array_filter($matrix,fn($m)=>!(bool)$m['can_view'])),
            'matrix_state_sha256'=>self::fingerprint($matrix),
            'existing_menu_active'=>$row===null?null:(bool)$row['is_active'],
            'automatic_grants'=>false,
        ];
    }

    public function apply(string $expected): array
    {
        $result = DB::transaction(function()use($expected){
            ErpFixBugV1I01Hf02MatrixWriter::lockMatrixWrites();
            $plan = $this->plan(true);
            if (str_starts_with($plan['status'],'SAFE_STOP')) return ['status'=>$plan['status'],'plan'=>$plan,'database_writes'=>0];
            $fingerprint=self::fingerprint($plan);
            if (!hash_equals($fingerprint,$expected)) return ['status'=>'SAFE_STOP_PREVIEW_CHANGED','database_writes'=>0];
            if ($plan['status']!=='READY_TO_APPLY') return ['status'=>$plan['status'],'database_writes'=>0];
            $writes=0;
            $id=$plan['current_menu']['id']??null;
            foreach($plan['missing_web_permissions'] as $permission){
                // Catalog registration only, not givePermissionTo/role grants.
                Permission::findOrCreate($permission,'web');
                $writes++;
            }
            $values=$plan['menu_changes'];
            if($values!==[]){
                if(Schema::hasColumn('access_menus','updated_at'))$values['updated_at']=now();
                if($plan['menu_action']==='INSERT'){
                    $id=(string)Str::ulid();
                    if(Schema::hasColumn('access_menus','created_at'))$values['created_at']=now();
                    DB::table('access_menus')->insert(['id'=>$id]+$values);
                    $writes++;
                }elseif($plan['menu_action']==='UPDATE_SAME_ID'){
                    DB::table('access_menus')->where('id',$id)->where('code',HrRegionService::MENU)->update($values);
                    $writes++;
                }else throw new RuntimeException('Unexpected menu action');
            }
            $after=$this->plan(true);
            if(!in_array($after['status'],['CATALOG_READY','CATALOG_DISABLED_REVIEW'],true)
                || (string)($after['current_menu']['id']??'')!==(string)$id
                || $after['matrix_state_sha256']!==$plan['matrix_state_sha256']){
                throw new RuntimeException('Catalog postcondition or Matrix preservation failed');
            }
            return ['status'=>'APPLIED_CATALOG_ONLY','menu_id'=>$id,'database_writes'=>$writes,
                'matrix_rows_preserved'=>$after['matrix_rows'],'menu_active'=>$after['existing_menu_active'],
                'note'=>'No automatic grants or Spatie pivots changed. Re-save authorized Matrix role/level as needed via User Management.'];
        },3);
        if (($result['database_writes']??0)>0) app(PermissionRegistrar::class)->forgetCachedPermissions();
        return $result;
    }
}
