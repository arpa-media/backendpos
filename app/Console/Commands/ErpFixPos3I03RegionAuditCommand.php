<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\HumanResource\FixPos3I03RegionCatalog;
use App\Services\HumanResource\HrRegionSchema;
use App\Services\HumanResource\HrRegionService;
use App\Services\UserManagementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ErpFixPos3I03RegionAuditCommand extends Command
{
    protected $signature='erp:fix-pos-3:i03-audit
        {--nisj= : Optional user Matrix/Spatie parity check, not echoed}
        {--json : JSON output}';
    protected $description='Read-only schema, region catalog and effective user access audit';

    public function handle(HrRegionSchema $schema,FixPos3I03RegionCatalog $catalog,HrRegionService $region):int
    {
        try{
            $plan=$catalog->plan();
            $structure=$schema->inspect();
            $counts=null;
            if($region->ready()){
                $counts=[
                    'regions'=>DB::table(HrRegionService::TABLE)->count(),
                    'active_regions'=>DB::table(HrRegionService::TABLE)->where('is_active',true)->count(),
                    'outlets_assigned'=>DB::table('outlets')->whereNotNull('region_id')->count(),
                    'outlets_unassigned'=>DB::table('outlets')->whereNull('region_id')->count(),
                    'outlets_linked_to_inactive_region'=>DB::table('outlets as o')->join(HrRegionService::TABLE.' as r','r.id','=','o.region_id')->where('r.is_active',false)->count(),
                ];
            }
            $probe=$this->probe();
            $status=($plan['status']==='CATALOG_READY'&&($structure['status']??null)==='SCHEMA_CATALOG_READY_UAT_PENDING'
                &&($plan['matrix_view_on_rows']??0)>0&&($probe===null||($probe['status']??null)==='MATRIX_SPATIE_PARITY'))
                ?'READ_ONLY_PASS_UAT_PENDING':'READ_ONLY_REVIEW';
            if(str_starts_with($plan['status'],'SAFE_STOP'))$status=$plan['status'];
            return $this->result($status,['catalog'=>$plan,'schema'=>$structure,'counts'=>$counts,'user_probe'=>$probe,
                'note'=>'No DB repair or grant. Matrix flags are authority; view OFF blocks all region CRUD even with stale Spatie permission. HTTP/backoffice UAT still required.']);
        }catch(Throwable $e){
            return $this->result('SAFE_STOP_AUDIT_ERROR',['error_type'=>get_class($e)]);
        }
    }

    private function probe():?array
    {
        $key=trim((string)$this->option('nisj'));
        if($key==='')return null;
        $users=User::query()->whereRaw('LOWER(TRIM(nisj)) = ?',[mb_strtolower($key)])->limit(2)->get();
        if($users->count()!==1)return ['status'=>'USER_NOT_FOUND_OR_AMBIGUOUS'];
        $user=$users->first();
        $svc=app(UserManagementService::class);
        $access=$svc->buildSessionAccess($user,null,true);
        $menu=collect($access['menus']??[])->first(fn($m)=>($m['code']??null)===HrRegionService::MENU
            &&($m['path']??null)===HrRegionService::PATH&&($m['portal_code']??null)==='human-resource');
        $desired=$svc->matrixPermissionNamesForUser($user);
        $spatie=$user->getAllPermissions()->where('guard_name','web')->pluck('name')->all();
        $expected=array_values(array_intersect(array_values(HrRegionService::PERMISSIONS),$desired));
        $actual=array_values(array_intersect(array_values(HrRegionService::PERMISSIONS),$spatie));
        $view=($menu['can_view']??false)===true;
        return [
            'status'=>$expected===$actual?'MATRIX_SPATIE_PARITY':'MATRIX_SPATIE_REVIEW',
            'user_active'=>(bool)($user->is_active??false),
            'canonical_menu_in_snapshot'=>$menu!==null,
            'effective_actions'=>[
                'view'=>$view,'create'=>$view&&($menu['can_create']??false)===true,
                'update'=>$view&&($menu['can_edit']??false)===true,'delete'=>$view&&($menu['can_delete']??false)===true,
            ],
            'matrix_permissions'=>$expected,'spatie_web_permissions'=>$actual,
            'missing_in_spatie'=>array_values(array_diff($expected,$actual)),
            'extra_in_spatie'=>array_values(array_diff($actual,$expected)),
        ];
    }

    private function result(string $status,array $body):int
    {
        $this->line(json_encode(['contract'=>'ERP-FIX-POS-3-V1-I03-DATA-WILAYAH-NAV','mode'=>'READ_ONLY','status'=>$status,'database_writes'=>0]+$body,
            JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE));
        return str_starts_with($status,'SAFE_STOP')?self::FAILURE:self::SUCCESS;
    }
}
