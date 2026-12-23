<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\{AccessLevel, AccessMenu, AccessRole, AccessRoleMenuPermission, User, UserAccessAssignment};
use App\Services\UserManagementService;
use App\Domain\PurchasingV2\ErpV8I03Hf06ApprovalPermissionNormalizer;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog;
use Illuminate\Support\Facades\{DB, Schema};
use RuntimeException;

/**
 * Maintenance only. Separate the storage of legacy inherited grants from the
 * existing I08 strict user-edit reconciliation. No login/HTTP writer.
 */
final class ErpFixBugV1I01Hf01SharedRole
{
    private const TABLES = ['roles','permissions','role_has_permissions','model_has_roles','model_has_permissions',
        'users','user_access_assignments','access_roles','access_levels','access_user_types','access_portals','access_menus',
        'access_role_menu_permissions','access_role_portal_permissions'];
    private string $morph;

    public function __construct(private readonly UserManagementService $matrix)
    {
        if (config('permission.teams',false) || !array_key_exists('web',(array)config('auth.guards',[]))) {
            throw new RuntimeException('HF01 requires teams=false and canonical WEB permission guard.');
        }
        foreach (['role_pivot_key'=>'role_id','permission_pivot_key'=>'permission_id','model_morph_key'=>'model_id'] as $key=>$value) {
            if ((config('permission.column_names.'.$key)??$value)!==$value) throw new RuntimeException('HF01 custom Spatie pivot keys unsupported.');
        }
        foreach (array_slice(self::TABLES,0,5) as $t) {
            if (config('permission.table_names.'.$t,$t)!==$t) throw new RuntimeException('HF01 custom Spatie table names unsupported.');
        }
        foreach (self::TABLES as $t) if (!Schema::hasTable($t)) throw new RuntimeException('HF01 required table missing: '.$t);
        $this->morph=(new User())->getMorphClass();
    }

    public function assertWritable(): void
    {
        if (!app()->isDownForMaintenance()) throw new RuntimeException('HF01 apply/restore requires artisan down and all other writers stopped.');
        if (DB::connection()->getDriverName()!=='mysql' || DB::connection()->getTablePrefix()!=='') throw new RuntimeException('HF01 writes require MySQL/MariaDB, no prefix.');
        foreach (self::TABLES as $t) {
            $engine=DB::selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$t]);
            if (strtoupper((string)($engine->engine??''))!=='INNODB') throw new RuntimeException('HF01 requires InnoDB: '.$t);
        }
    }

    private function lock($q,bool $lock) { return $lock?$q->lockForUpdate():$q; }
    private function ids($values): array { return ErpFixBugV1I01Hf01Plan::ids($values->all()); }
    private function rows($q,bool $lock): array
    {
        return $this->lock($q,$lock)->get()->map(fn($r)=>(array)$r)->all();
    }

    private function ownedNames(): array
    {
        $names=['auth.me','owner_overview.sale_detail.view'];
        foreach (DB::table('access_menus')->get(array_values(ErpFixBugV1I01Hf01Plan::FLAGS)) as $row) {
            foreach (ErpFixBugV1I01Hf01Plan::FLAGS as $column) {
                $name=trim((string)($row->$column??''));
                if ($name!=='') $names[]=$name;
            }
        }
        foreach (FundRequestV2V7I02MatrixCatalog::chamberEntitlements() as $d) {
            $names[]=$d['approval_view']; $names[]=$d['approval_process'];
        }
        return ErpFixBugV1I01Hf01Plan::ids($names);
    }

    /** Exact existing CASHIER/OUTLET POS portal. No portal ON, no menu view, no new route. */
    private function policy(bool $lock): array
    {
        $r=$this->lock(AccessRole::query()->where('code','CASHIER'),$lock)->get();
        $l=$this->lock(AccessLevel::query()->where('code','OUTLET'),$lock)->get();
        if ($r->count()!==1 || $l->count()!==1 || !$r[0]->is_active || !$l[0]->is_active
            || $r[0]->spatie_role_name!=='cashier' || $r[0]->userType?->code!=='POS' || !$r[0]->userType?->is_active) {
            throw new RuntimeException('HF01 expected unique active CASHIER (POS)/OUTLET, mapped cashier.');
        }
        $role=$r[0]; $level=$l[0];
        $a=new UserAccessAssignment(['access_role_id'=>$role->id,'access_level_id'=>$level->id]);
        $a->setRelation('role',$role); $a->setRelation('level',$level);
        $snapshot=$this->matrix->buildSessionAccess(new User(),$a,true);
        $defs=ErpFixBugV1I01Hf01Plan::definitions();
        $projection=ErpFixBugV1I01Hf01Plan::projection($snapshot,array_column($defs,'code'));
        $candidates=[];
        foreach ($snapshot['menus'] as $m) {
            if ($m['can_view'] && $m['permission_view']==='pos.checkout' && in_array($m['portal_code'],['pos','sales'],true)
                && ($projection['portals'][(string)$m['portal_id']]??false)) {
                $candidates[$m['portal_code']][(string)$m['portal_id']]=true;
            }
        }
        $preferred=$candidates['pos']??$candidates['sales']??[];
        if (count($preferred)!==1) throw new RuntimeException('HF01 target checkout portal is hidden/missing/ambiguous; no portal promotion attempted.');
        $portalId=(string)array_key_first($preferred);
        $entries=[];
        foreach ($defs as $d) {
            $q=DB::table('access_menus')->where(fn($q)=>$q->where('code',$d['code'])->orWhere('path',$d['path']))->orderBy('id');
            $found=$this->rows($q,$lock);
            if (count($found)>1) throw new RuntimeException('HF01 duplicate POS policy catalog.');
            $menu=$found[0]??null; $all=[]; $exact=null;
            if ($menu) {
                foreach ($d+['portal_id'=>$portalId] as $k=>$v) {
                    $actual=$menu[$k]??null;
                    if (is_bool($v)) $actual=(bool)$actual;
                    if (is_int($v)) $actual=(int)$actual;
                    if ($actual!==$v) throw new RuntimeException('HF01 existing policy menu definition differs: '.$d['code']);
                }
                $all=$this->rows(DB::table('access_role_menu_permissions')->where('menu_id',$menu['id'])->orderBy('id'),$lock);
                foreach ($all as $row) {
                    if ((string)$row['access_role_id']===(string)$role->id && (string)$row['access_level_id']===(string)$level->id) {
                        if ($exact!==null) throw new RuntimeException('HF01 duplicate exact policy row.');
                        $exact=$row;
                    }
                }
            }
            $entries[]=['definition'=>$d,'menu'=>$menu,'all_rows'=>$all,'exact'=>$exact];
        }
        $targets=$this->rows(DB::table('user_access_assignments')->where('access_role_id',$role->id)
            ->where('access_level_id',$level->id)->orderBy('user_id')->orderBy('id'),$lock);
        $targetIds=ErpFixBugV1I01Hf01Plan::ids(array_column($targets,'user_id'));
        if (count($targets)!==count($targetIds)) throw new RuntimeException('HF01 duplicate CASHIER/OUTLET assignment.');
        return ['role_id'=>(string)$role->id,'level_id'=>(string)$level->id,'portal_id'=>$portalId,
            'projection'=>$projection,'entries'=>$entries,'targets'=>$targetIds];
    }

    public function plan(string $name,bool $lock=false): array
    {
        if ($name==='' || trim($name)!==$name) throw new RuntimeException('HF01 exact WEB role name required.');
        $chosen=$this->rows(DB::table('roles')->where('guard_name','web')->where('name',$name)->orderBy('id'),$lock);
        if (count($chosen)!==1 || $chosen[0]['name']!==$name) throw new RuntimeException('HF01 exact unique WEB role not found.');
        $roleId=(string)$chosen[0]['id'];
        $mappings=$this->rows(DB::table('access_roles')->where('spatie_role_name',$name)->orderBy('id'),$lock);
        if (!$mappings || !array_filter($mappings,fn($r)=>(bool)$r['is_active'])) throw new RuntimeException('HF01 unmapped/inactive legacy role requires separate review.');
        foreach ($mappings as $mapped) if ($mapped['spatie_role_name']!==$name) throw new RuntimeException('HF01 mapping case differs from exact role name.');
        $owned=$this->ownedNames();
        $policy=$name==='cashier'?$this->policy($lock):null;
        $roleMembers=$this->rows(DB::table('model_has_roles')->where('role_id',$roleId)->orderBy('model_type')->orderBy('model_id'),$lock);
        $holders=[];
        foreach ($roleMembers as $m) {
            if ($m['model_type']!==$this->morph) throw new RuntimeException('HF01 non-User role member; no writes.');
            $holders[]=(string)$m['model_id'];
        }
        $holders=ErpFixBugV1I01Hf01Plan::ids($holders);
        $ids=ErpFixBugV1I01Hf01Plan::ids(array_merge($holders,$policy['targets']??[]));
        $active=[]; $memberships=[]; $assignments=[]; $direct=[];
        foreach (array_chunk($ids,200) as $chunk) {
            $users=$this->rows(DB::table('users')->whereIn('id',$chunk)->orderBy('id')->select('id','is_active'),$lock);
            foreach ($users as $u) $active[(string)$u['id']]=(bool)$u['is_active'];
            foreach ($this->rows(DB::table('model_has_roles')->where('model_type',$this->morph)->whereIn('model_id',$chunk)->orderBy('model_id')->orderBy('role_id'),$lock) as $m) {
                $memberships[(string)$m['model_id']][]=(string)$m['role_id'];
            }
            foreach ($this->rows(DB::table('model_has_permissions')->where('model_type',$this->morph)->whereIn('model_id',$chunk)->orderBy('model_id')->orderBy('permission_id'),$lock) as $m) {
                $direct[(string)$m['model_id']][]=(string)$m['permission_id'];
            }
            foreach ($this->rows(DB::table('user_access_assignments')->whereIn('user_id',$chunk)->orderBy('user_id')->orderBy('id')
                ->select('id','user_id','access_role_id','access_level_id'),$lock) as $a) {
                $assignments[(string)$a['user_id']][]=$a;
            }
        }
        if (count($active)!==count($ids)) throw new RuntimeException('HF01 orphan role holder or assigned user; no writes.');
        $roleIds=ErpFixBugV1I01Hf01Plan::ids(array_merge([$roleId],...array_values($memberships)));
        $roles=[]; $grants=[]; $permissionIds=[];
        foreach (array_chunk($roleIds,200) as $chunk) {
            foreach ($this->rows(DB::table('roles')->whereIn('id',$chunk)->orderBy('id')->select('id','name','guard_name'),$lock) as $r) {
                $roles[(string)$r['id']]=['name'=>(string)$r['name'],'guard'=>(string)$r['guard_name']];
                $grants[(string)$r['id']]=[];
            }
            foreach ($this->rows(DB::table('role_has_permissions')->whereIn('role_id',$chunk)->orderBy('role_id')->orderBy('permission_id'),$lock) as $g) {
                $grants[(string)$g['role_id']][]=(string)$g['permission_id'];
                $permissionIds[]=(string)$g['permission_id'];
            }
        }
        if (count($roles)!==count($roleIds)) throw new RuntimeException('HF01 dangling role membership.');
        $approved=[]; $catalog=[];
        if ($policy) {
            $p=$this->rows(DB::table('permissions')->where('guard_name','web')->whereIn('name',ErpFixBugV1I01Hf01Plan::PERMISSIONS)->orderBy('id'),$lock);
            foreach ($p as $row) {
                if (isset($approved[$row['name']]) || !in_array($row['name'],$owned,true)) throw new RuntimeException('HF01 missing/duplicate/unowned reviewed WEB permission.');
                $approved[$row['name']]=(string)$row['id'];
            }
            if (count($approved)!==3) throw new RuntimeException('HF01 required existing WEB POS permissions missing.');
            ksort($approved,SORT_STRING);
        }
        $permissionIds=ErpFixBugV1I01Hf01Plan::ids(array_merge($permissionIds,array_values($approved),...array_values($direct)));
        // Include the whole ID/name catalog so an empty role's detached edges
        // still have a stable verified identity in before/after/restore snapshots.
        foreach ($this->rows(DB::table('permissions')->orderBy('id')->select('id','name','guard_name'),$lock) as $p) {
            $catalog[(string)$p['id']]=['name'=>(string)$p['name'],'guard'=>(string)$p['guard_name']];
        }
        foreach ($permissionIds as $pid) if (!isset($catalog[$pid])) throw new RuntimeException('HF01 dangling permission pivot.');
        foreach ($grants as $rid=>&$list) {
            $list=ErpFixBugV1I01Hf01Plan::ids($list);
            foreach ($list as $pid) if ($catalog[$pid]['guard']!==$roles[$rid]['guard']) throw new RuntimeException('HF01 cross-guard inherited grant requires separate review.');
        }
        unset($list); ksort($roles,SORT_STRING); ksort($grants,SORT_STRING); ksort($catalog,SORT_STRING);
        $move=[]; $preserved=[];
        foreach ($grants[$roleId] as $pid) {
            $p=$catalog[$pid];
            if (in_array($p['name'],$owned,true)) {
                // Do not alter the direct/inherited purchasing approval invariant.
                if (str_starts_with($p['name'],'purchasing_v2.approval.') || str_contains($p['name'],'approve_')
                    || str_starts_with($p['name'],'purchasing.fund_request.')) {
                    throw new RuntimeException('HF01 approval-related inherited grant requires separate review: '.$p['name']);
                }
                $move[]=$pid;
            } else $preserved[]=$pid;
        }
        $out=[]; $targetSet=array_fill_keys($policy['targets']??[],true); $holderSet=array_fill_keys($holders,true);
        foreach ($ids as $uid) {
            $roleList=ErpFixBugV1I01Hf01Plan::ids($memberships[$uid]??[]);
            $isHolder=isset($holderSet[$uid]);
            if ($isHolder!==in_array($roleId,$roleList,true)) throw new RuntimeException('HF01 selected membership drift.');
            $assignment=$assignments[$uid]??[];
            $target=isset($targetSet[$uid]);
            if ($target && (count($assignment)!==1 || (string)$assignment[0]['access_role_id']!==$policy['role_id']
                || (string)$assignment[0]['access_level_id']!==$policy['level_id'])) throw new RuntimeException('HF01 target assignment changed or duplicated.');
            $remaining=[];
            foreach ($roleList as $rid) $remaining=array_merge($remaining,$rid===$roleId?$preserved:$grants[$rid]);
            $delta=ErpFixBugV1I01Hf01Plan::member($direct[$uid]??[],$isHolder?$move:[],$remaining,
                $target&&$active[$uid]?array_values($approved):[]);
            $out[]=['id'=>$uid,'active'=>$active[$uid],'target'=>$target,'holder'=>$isHolder,'assignments'=>$assignment,'roles'=>$roleList,'delta'=>$delta];
        }
        return ['version'=>1,'database'=>DB::connection()->getDatabaseName(),'morph'=>$this->morph,'role'=>$name,'role_id'=>$roleId,
            'mappings'=>$mappings,'roles'=>$roles,'grants'=>$grants,'catalog'=>$catalog,'move'=>$move,'preserved'=>$preserved,
            'approved'=>$approved,'policy'=>$policy,'members'=>$out];
    }

    public function summary(array $p): array
    {
        $names=fn(array $ids)=>array_map(fn($id)=>$p['catalog'][$id]['name'].'@'.$p['catalog'][$id]['guard'],$ids);
        $groups=[]; $users=0; $added=0; $policyAdds=0; $inactiveTargets=0; $changes=[];
        foreach ($p['members'] as $m) {
            $delta=$m['delta'];
            if ($m['holder']) $users++;
            if ($m['target']&&!$m['active']) $inactiveTargets++;
            $added+=count($delta['insert']); $policyAdds+=count($delta['effective_added']);
            $a=count($m['assignments'])===1?$m['assignments'][0]:[];
            $key=($a['access_role_id']??'UNASSIGNED_OR_AMBIGUOUS').'|'.($a['access_level_id']??'BASE').'|'.($m['active']?'active':'inactive');
            if (!isset($groups[$key])) $groups[$key]=['members'=>0,'direct_inserts'=>0,'effective_additions'=>0];
            $groups[$key]['members']++; $groups[$key]['direct_inserts']+=count($delta['insert']); $groups[$key]['effective_additions']+=count($delta['effective_added']);
            if ($delta['effective_added']) $changes[]=['user_sha256'=>substr(hash('sha256',$m['id']),0,16),'add'=>$names($delta['effective_added'])];
        }
        ksort($groups,SORT_STRING);
        $policy=null;
        if ($p['policy']) {
            $raw=$p['policy']['projection']['names'];
            $expected=ErpFixBugV1I01Hf01Plan::ids(ErpV8I03Hf06ApprovalPermissionNormalizer::reconcile(
                array_merge($raw,ErpFixBugV1I01Hf01Plan::PERMISSIONS),[],'CASHIER','OUTLET'));
            $policy=['scope'=>'CASHIER/OUTLET','portal_id'=>$p['policy']['portal_id'],'target_users'=>count($p['policy']['targets']),
                'matrix_expected_after_count'=>count($expected),'matrix_expected_after'=>$expected,
                'matrix_note'=>'The next explicit user role save may materialize all of these ON grants for that account. Review before editing.',
                'inactive_targets_skipped_for_new_grants'=>$inactiveTargets,
                'permissions'=>array_keys($p['approved']),
                'rows'=>array_map(fn($e)=>['code'=>$e['definition']['code'],'permission'=>$e['definition']['permission_update'],
                    'create_menu'=>$e['menu']===null,'current_exact_edit'=>(bool)($e['exact']['can_edit']??false)],$p['policy']['entries'])];
        }
        return ['role'=>$p['role'],'role_id'=>$p['role_id'],'matrix_mappings'=>array_column($p['mappings'],'code'),
            'role_members'=>$users,'affected_users'=>count($p['members']),'edges_to_materialize'=>$names($p['move']),
            'non_matrix_edges_preserved'=>$names($p['preserved']),'direct_inserts'=>$added,'effective_additions'=>$policyAdds,
            'effective_removals'=>0,'policy'=>$policy,'groups_by_role_id_level_id'=>$groups,'effective_additions_by_user'=>$changes,
            'note'=>'Existing effective rights preserved except three approved grants for active CASHIER/OUTLET. Existing direct Matrix drift is NOT bulk-reconciled; explicit User Management save performs strict I08 parity.'];
    }

    public function hasChanges(array $p): bool
    {
        if ($p['move']) return true;
        foreach ($p['members'] as $m) if ($m['delta']['insert']) return true;
        foreach ($p['policy']['entries']??[] as $e) {
            $r=$e['exact'];
            if (!$r || !(bool)$r['can_edit'] || (bool)$r['can_view'] || (bool)$r['can_create'] || (bool)$r['can_delete']) return true;
        }
        return false;
    }

    /** Operator review fingerprint is verified by CLI before calling. Caller owns transaction. */
    public function apply(array $p): array
    {
        if ($p['policy']) {
            $scope=$p['policy'];
            foreach ($scope['entries'] as $entry) {
                $def=$entry['definition'];
                // Existing policy-only menu is verified in plan; no other catalog row is touched.
                $menu=$entry['menu'] ? AccessMenu::query()->findOrFail($entry['menu']['id'])
                    : AccessMenu::query()->create($def+['portal_id'=>$scope['portal_id']]);
                $flags=['can_view'=>false,'can_create'=>false,'can_edit'=>true,'can_delete'=>false];
                $row=$entry['exact'] ? AccessRoleMenuPermission::query()->findOrFail($entry['exact']['id'])
                    : new AccessRoleMenuPermission(['access_role_id'=>$scope['role_id'],'access_level_id'=>$scope['level_id'],'menu_id'=>$menu->id]);
                $row->fill($flags);
                if (!$row->exists || $row->isDirty()) $row->save();
            }
            $probe=$this->policy(true);
            ErpFixBugV1I01Hf01Plan::assertPolicyChange($scope['projection'],$probe['projection']);
            // Use actual read-only production normalizer on an existing target as a second independent check.
            foreach ($p['members'] as $m) {
                if (!$m['target'] || !$m['active']) continue;
                $actual=$this->matrix->matrixPermissionNamesForUser(User::query()->findOrFail($m['id']));
                if (array_diff(ErpFixBugV1I01Hf01Plan::PERMISSIONS,$actual)) throw new RuntimeException('HF01 target resolver did not authorize reviewed POS permission.');
                break;
            }
        }
        $inserts=[];
        foreach ($p['members'] as $m) foreach ($m['delta']['insert'] as $pid) {
            $inserts[]=['permission_id'=>$pid,'model_type'=>$this->morph,'model_id'=>$m['id']];
        }
        foreach (array_chunk($inserts,500) as $chunk) DB::table('model_has_permissions')->insert($chunk);
        if ($p['move']) {
            $n=DB::table('role_has_permissions')->where('role_id',$p['role_id'])->whereIn('permission_id',$p['move'])->delete();
            if ($n!==count($p['move'])) throw new RuntimeException('HF01 role edge count drift.');
        }
        $post=$this->plan($p['role'],true);
        $expectedGrants=$p['grants']; $expectedGrants[$p['role_id']]=$p['preserved'];
        if ($post['grants']!==$expectedGrants || $post['roles']!==$p['roles'] || $post['mappings']!==$p['mappings']
            || $post['catalog']!==$p['catalog'] || count($post['members'])!==count($p['members']) || $post['move'] || $this->hasChanges($post)) {
            throw new RuntimeException('HF01 postwrite grant/catalog/scope mismatch; rolled back.');
        }
        if ($p['policy']) {
            ErpFixBugV1I01Hf01Plan::assertPolicyChange($p['policy']['projection'],$post['policy']['projection']);
            if ($post['policy']['targets']!==$p['policy']['targets'] || $post['policy']['portal_id']!==$p['policy']['portal_id']) {
                throw new RuntimeException('HF01 policy scope drift; rolled back.');
            }
            foreach ($p['policy']['entries'] as $i=>$old) {
                $new=$post['policy']['entries'][$i];
                $other=fn($entry)=>array_values(array_filter($entry['all_rows'],fn($r)=>($entry['exact']['id']??null)!==$r['id']));
                if ($other($old)!==$other($new)) throw new RuntimeException('HF01 another Matrix scope changed.');
            }
        }
        foreach ($p['members'] as $i=>$m) {
            $actual=$post['members'][$i];
            $a=$actual; $b=$m; unset($a['delta'],$b['delta']);
            if ($a!==$b || $actual['delta']['direct']!==$m['delta']['after_direct']
                || $actual['delta']['effective_before']!==$m['delta']['effective_after']) {
                throw new RuntimeException('HF01 postwrite member effective/direct parity mismatch; rolled back.');
            }
        }
        return $post;
    }

    /** Restore only exact verified pre-UAT state. Refuse after any scoped drift. */
    public function restore(array $before,array $post): void
    {
        if ($this->plan($before['role'],true)!==$post) throw new RuntimeException('HF01 restore refused: scoped database changed since apply.');
        foreach ($before['members'] as $m) {
            $ids=$m['delta']['insert'];
            if ($ids && DB::table('model_has_permissions')->where('model_type',$this->morph)->where('model_id',$m['id'])
                ->whereIn('permission_id',$ids)->delete()!==count($ids)) throw new RuntimeException('HF01 restore direct count mismatch.');
        }
        foreach ($before['move'] as $pid) DB::table('role_has_permissions')->insert(['role_id'=>$before['role_id'],'permission_id'=>$pid]);
        foreach ($before['policy']['entries']??[] as $i=>$entry) {
            $after=$post['policy']['entries'][$i];
            if ($entry['exact']) {
                $raw=$entry['exact']; $id=$raw['id']; unset($raw['id']);
                DB::table('access_role_menu_permissions')->where('id',$id)->update($raw);
            } else {
                if (DB::table('access_role_menu_permissions')->where('id',$after['exact']['id'])->delete()!==1) throw new RuntimeException('HF01 restore exact row missing.');
            }
            if (!$entry['menu']) {
                if (DB::table('access_role_menu_permissions')->where('menu_id',$after['menu']['id'])->exists()) throw new RuntimeException('HF01 policy menu now referenced by other scope.');
                if (DB::table('access_menus')->where('id',$after['menu']['id'])->delete()!==1) throw new RuntimeException('HF01 restore catalog row missing.');
            }
        }
        if ($this->plan($before['role'],true)!==$before) throw new RuntimeException('HF01 restore state mismatch; rolled back.');
    }
}
