<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserAccessAssignment;
use App\Services\UserManagementService;
use App\Services\Security\ErpFixBugV1I01Hf02MatrixWriter;
use App\Support\ErpFixV1I10LegacyMatrixCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Catalog-only recovery. Never grants a role, menu flag, user permission,
 * or portal; existing User Management owns all Matrix/Spatie writes.
 */
final class ErpFixPos3I01Hf01DiscountPolicyCommand extends Command
{
    private const CONTRACT = 'ERP-FIX-POS-3-V1-I01-HF01-SQUAD-RUNTIME-RECOVERY';
    private const CODE = 'erpfix-i01-hf01-pos-discount-view';
    private const PERMISSION = 'discount.view';
    private const NAME = 'Policy Only · POS Diskon (View)';
    private const FLAGS = ['can_view','can_create','can_edit','can_delete'];

    protected $signature = 'erp:fix-pos-3:i01-hf01-policy
        {--cashier-nisj= : Exact NISJ of existing cashier; never printed}
        {--apply : Explicitly register or safely reactivate catalog only}
        {--json : JSON output (always JSON)}';
    protected $description = 'Preview/register the existing discount.view POS policy in Access Matrix without granting access';

    public function handle(UserManagementService $matrix): int
    {
        $apply = (bool)$this->option('apply');
        $report = ['contract'=>self::CONTRACT,'mode'=>$apply?'APPLY':'DRY_RUN',
            'database_writes'=>0,'matrix_grants_written'=>0,'spatie_grants_written'=>0];
        $key = mb_strtolower(trim((string)$this->option('cashier-nisj')));
        if ($key === '') return $this->finish($report+['status'=>'SAFE_STOP_CASHIER_NISJ_REQUIRED'], self::FAILURE);

        try {
            foreach (['users'=>['id','nisj','is_active'],
                'user_access_assignments'=>['user_id','access_role_id','access_level_id'],
                'access_portals'=>['id','code','name','is_active'],
                'access_menus'=>['id','portal_id','code','name','path','sort_order','permission_view',
                    'permission_create','permission_update','permission_delete','is_active','created_at','updated_at'],
                'access_role_menu_permissions'=>['menu_id','can_view','can_create','can_edit','can_delete'],
                'permissions'=>['id','name','guard_name'],'roles'=>['id']] as $table=>$columns) {
                if (!Schema::hasColumns($table,$columns))
                    return $this->finish($report+['status'=>'SAFE_STOP_SCHEMA','table'=>$table], self::FAILURE);
            }
            if ($apply) {
                if (!in_array(DB::connection()->getDriverName(), ['mysql','mariadb'],true)
                    || DB::connection()->getTablePrefix()!=='')
                    return $this->finish($report+['status'=>'SAFE_STOP_UNSUPPORTED_DATABASE'],self::FAILURE);
                foreach (['roles','access_menus','access_role_menu_permissions'] as $table) {
                    $engine=DB::selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$table]);
                    if (strtoupper((string)($engine->engine??''))!=='INNODB')
                        return $this->finish($report+['status'=>'SAFE_STOP_NON_TRANSACTIONAL_TABLE','table'=>$table],self::FAILURE);
                }
            }
            // On apply the existing Matrix writer's lock serializes catalog
            // registration with role/menu saves. Use the exact same plan inside transaction.
            $inspect = fn () => $this->plan($matrix,$key,$apply);
            $result = $apply ? DB::transaction(function () use ($inspect) {
                ErpFixBugV1I01Hf02MatrixWriter::lockMatrixWrites();
                return $inspect();
            },3) : $inspect();
            $output = array_merge($report,$result);
            return $this->finish($output,str_starts_with($result['status'],'SAFE_STOP')?self::FAILURE:self::SUCCESS);
        } catch (Throwable $e) {
            // Transaction rolled back. Do not emit SQL/bindings, names or NISJ.
            return $this->finish($report+['status'=>'SAFE_STOP_ERROR','error_type'=>get_class($e)],self::FAILURE);
        }
    }

    private function plan(UserManagementService $matrix,string $key,bool $apply): array
    {
        $users = User::query()->whereRaw('LOWER(TRIM(nisj)) = ?',[$key])->limit(2)->get();
        if ($users->count()!==1 || !(bool)$users->first()->is_active)
            return ['status'=>'SAFE_STOP_CASHIER_MISSING_INACTIVE_OR_AMBIGUOUS'];
        $user=$users->first();
        $assignments=UserAccessAssignment::query()->with(['role.userType','level'])
            ->where('user_id',$user->getKey())->limit(2)->get();
        if ($assignments->count()!==1) return ['status'=>'SAFE_STOP_ASSIGNMENT_MISSING_OR_AMBIGUOUS'];
        $a=$assignments->first();
        if (!(bool)($a->role?->is_active??false) || !(bool)($a->role?->userType?->is_active??false)
            || ($a->access_level_id!==null && !(bool)($a->level?->is_active??false)))
            return ['status'=>'SAFE_STOP_ASSIGNMENT_INACTIVE'];
        $before=$matrix->buildSessionAccess($user,$a,true);
        $info=['role_code'=>(string)$a->role->code,'level_code'=>$a->level?->code,'user_type_code'=>(string)$a->role->userType->code];
        $effectiveNames=$this->permissionNames($before);
        $info['matrix_discount_before']=in_array(self::PERMISSION,$effectiveNames,true);
        $info['spatie_web_discount_before']=$user->getAllPermissions()->contains(
            fn($p)=>(string)$p->name===self::PERMISSION && (string)$p->guard_name==='web');
        // Pick only an already visible POS checkout portal. Do not enable
        // another portal to make this policy usable. Prefer canonical POS.
        $visible=collect($before['portals']??[])->filter(fn($r)=>($r['can_view']??false)===true)->keyBy('id');
        $candidates=[];
        foreach ($before['menus']??[] as $m) {
            $code=$m['portal_code']??'';
            $id=(string)($m['portal_id']??'');
            if (($m['can_view']??false)===true && ($m['permission_view']??null)==='pos.checkout'
                && in_array($code,['pos','sales'],true) && $visible->has($id)) $candidates[$code][$id]=true;
        }
        $preferred=$candidates['pos']??$candidates['sales']??[];
        if (count($preferred)!==1) return $info+['status'=>'SAFE_STOP_CHECKOUT_PORTAL_MISSING_OR_AMBIGUOUS'];
        $portalId=(string)array_key_first($preferred);
        $portal=$visible->get($portalId);
        $info['portal']=['code'=>$portal['code'],'id'=>$portalId,'name'=>$portal['name']];
        $permission=DB::table('permissions')->where('name',self::PERMISSION)->where('guard_name','web')->get(['name','guard_name']);
        if ($permission->count()!==1 || $permission[0]->name!==self::PERMISSION || $permission[0]->guard_name!=='web')
            return $info+['status'=>'SAFE_STOP_WEB_PERMISSION_MISSING_OR_AMBIGUOUS'];

        // Reuse the exact earlier policy identity; accept another safe policy
        // mapping to the same permission in the target portal, never duplicate.
        $path=ErpFixV1I10LegacyMatrixCatalog::PATH_PREFIX.self::CODE;
        $query=DB::table('access_menus')->where(function ($q) use ($path,$portalId) {
            $q->where('code',self::CODE)->orWhere('path',$path)
              ->orWhere(function ($q) use ($portalId) {
                  $q->where('portal_id',$portalId)->where('permission_update',self::PERMISSION);
              });
        })->orderBy('id');
        if ($apply) $query->lockForUpdate();
        $rows=$query->get()->filter(fn($r)=>
            strcasecmp((string)$r->code,self::CODE)===0 || strcasecmp((string)$r->path,$path)===0
            || ErpFixV1I10LegacyMatrixCatalog::isPolicyPath($r->path))->values();
        if ($rows->count()>1) return $info+['status'=>'SAFE_STOP_DUPLICATE_POLICY','policy_count'=>$rows->count()];
        $row=$rows->first();
        if ($row) {
            $info['policy']=['code'=>$row->code,'name'=>$row->name,'path'=>$row->path,'active'=>(bool)$row->is_active];
            if ((string)$row->portal_id!==$portalId || !ErpFixV1I10LegacyMatrixCatalog::isPolicyPath($row->path)
                || $row->permission_update!==self::PERMISSION || $row->permission_view!==null
                || $row->permission_create!==null || $row->permission_delete!==null)
                return $info+['status'=>'SAFE_STOP_EXISTING_POLICY_CONFLICT'];
            if ((bool)$row->is_active) return $info+['status'=>'ALREADY_PRESENT','next'=>'Refresh User Management and enable Edit for this role/level; audit again.'];
            // No resurrection of historical grants. Inactive policy rows with
            // any true grants need an explicit separate access review.
            $grantCount=DB::table('access_role_menu_permissions')->where('menu_id',$row->id)
                ->where(function ($q) { foreach (self::FLAGS as $flag) $q->orWhere($flag,true); })->count();
            if ($grantCount>0) return $info+['status'=>'SAFE_STOP_INACTIVE_POLICY_HAS_GRANTS','stored_grant_rows'=>$grantCount];
            $action='REACTIVATE_NO_GRANTS';
        } else {
            $info['policy']=['code'=>self::CODE,'name'=>self::NAME,'path'=>$path,'active'=>true];
            $action='CREATE_POLICY';
        }
        if (!$apply) return $info+['status'=>'READY_TO_APPLY','action'=>$action,'next'=>'Run the same command with --apply; then enable Edit in Access Matrix.'];

        if ($row) {
            $changed=DB::table('access_menus')->where('id',$row->id)->where('is_active',false)
                ->update(['is_active'=>true,'updated_at'=>now()]);
            $id=(string)$row->id;
        } else {
            $id=(string)Str::ulid();
            $changed=DB::table('access_menus')->insert(['id'=>$id,'portal_id'=>$portalId,'code'=>self::CODE,
                'name'=>self::NAME,'path'=>$path,'sort_order'=>9900,'permission_view'=>null,
                'permission_create'=>null,'permission_update'=>self::PERMISSION,'permission_delete'=>null,
                'is_active'=>true,'created_at'=>now(),'updated_at'=>now()])?1:0;
        }
        // Verify the new catalog entry is visible to the Matrix but remains
        // ungranted and does not change effective existing permissions/portals.
        $after=$matrix->buildSessionAccess($user,$a,true);
        $entry=collect($after['menus']??[])->firstWhere('id',$id);
        if ($changed!==1 || !$entry || ($entry['permission_update']??null)!==self::PERMISSION
            || collect(self::FLAGS)->contains(fn($f)=>($entry[$f]??false)!==false)
            || $effectiveNames!==$this->permissionNames($after)
            || $before['portals']!==$after['portals'])
            throw new \RuntimeException('Policy registration changed access; rolled back.');
        $info['policy']['active']=true;
        return $info+['status'=>'CATALOG_REGISTERED','action'=>$action,'database_writes'=>1,
            'next'=>'Refresh User Management; enable Edit in the indicated role/level; do not enable View/Create/Delete; run I01 audit.'];
    }

    private function permissionNames(array $snapshot): array
    {
        $names=[];
        foreach ($snapshot['menus']??[] as $menu) {
            foreach (['can_view'=>'permission_view','can_create'=>'permission_create',
                'can_edit'=>'permission_update','can_delete'=>'permission_delete'] as $flag=>$column)
                if (($menu[$flag]??false)===true && !empty($menu[$column])) $names[]=(string)$menu[$column];
        }
        $names=array_values(array_unique($names)); sort($names,SORT_STRING);
        return $names;
    }

    private function finish(array $result,int $exit): int
    {
        $this->line(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE));
        return $exit;
    }
}
