<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\{AccessRole, AccessLevel, User, UserAccessAssignment};
use App\Services\UserManagementService;
use App\Domain\PurchasingV2\ErpV8I03Hf06ApprovalPermissionNormalizer;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog;
use Illuminate\Support\Facades\{DB, Schema, Log};
use Spatie\Permission\PermissionRegistrar;
use RuntimeException;

/**
 * Explicit User Management writes only. Matrix role/level is desired authority;
 * Spatie is its projection, not a second business permission source.
 * Existing canonical Spatie role names are retained for POS compatibility.
 */
final class ErpFixBugV1I01Hf02MatrixWriter
{
    private const TABLES=['roles','permissions','role_has_permissions','model_has_roles','model_has_permissions'];
    private const APPROVAL_PREFIX='purchasing_v2.approval.chamber.';

    /** Must be first operation in explicit outer Matrix mutation transaction. */
    public static function lockMatrixWrites(): void
    {
        if (DB::transactionLevel()<1) throw new RuntimeException('HF02 Matrix write lock requires a transaction.');
        if (config('permission.table_names.roles','roles')!=='roles') throw new RuntimeException('HF02 custom role table unsupported.');
        DB::table('roles')->orderBy('id')->lockForUpdate()->get(['id']);
    }

    public function reconcile(array $userIds,string $accessRoleId,?string $accessLevelId,array $desiredNames,bool $reassignRole=true): array
    {
        if (config('permission.teams',false)||!array_key_exists('web',(array)config('auth.guards',[]))) {
            throw new RuntimeException('HF02 requires canonical WEB Spatie guard and teams=false.');
        }
        foreach (['role_pivot_key'=>'role_id','permission_pivot_key'=>'permission_id','model_morph_key'=>'model_id'] as $key=>$value) {
            if ((config('permission.column_names.'.$key)??$value)!==$value) throw new RuntimeException('HF02 custom pivot schema unsupported.');
        }
        foreach (self::TABLES as $table) {
            if (config('permission.table_names.'.$table,$table)!==$table||!Schema::hasTable($table)) {
                throw new RuntimeException('HF02 expected standard Spatie table: '.$table);
            }
        }
        $ids=ErpFixBugV1I01Hf02MatrixPlan::ids($userIds);
        $stats=['users'=>count($ids),'changed'=>0,'permissions_added'=>0,'permissions_removed'=>0,'roles_added'=>0,'roles_removed'=>0,
            'legacy_edges_detached'=>0,'legacy_direct_copies'=>0,'legacy_approval_off_not_copied'=>0,'catalog_created'=>0];
        if (!$ids) return $stats;
        if (in_array('',$ids,true)) throw new RuntimeException('HF02 empty user ID.');
        $desiredNames=ErpFixBugV1I01Hf02MatrixPlan::ids($desiredNames);
        $morph=(new User())->getMorphClass();

        return DB::transaction(function()use($ids,$accessRoleId,$accessLevelId,$desiredNames,$stats,$morph) {
            // Every HF02 writer takes the same small role-catalog row lock before
            // touching role/permission pivots; this serializes shared-role detachment
            // with membership changes. Never run old seeders/maintenance concurrently.
            self::lockMatrixWrites();

            $role=AccessRole::query()->with('userType')->find($accessRoleId);
            $level=$accessLevelId===null?null:AccessLevel::query()->find($accessLevelId);
            if (!$role || !$role->is_active || !$role->userType?->is_active || ($accessLevelId!==null&&(!$level||!$level->is_active))) {
                throw new RuntimeException('HF02 inactive or missing Access Role/User Type/Level.');
            }
            $roleCode=strtoupper(trim((string)$role->code)); $levelCode=(string)($level?->code??'');
            $this->assertApprovalContract($roleCode,$levelCode,$desiredNames);
            $owned=$this->ownedNames();
            if ($unknown=array_diff($desiredNames,$owned)) throw new RuntimeException('HF02 desired permission is absent from Matrix catalog: '.implode(', ',$unknown));

            // Check EVERY target assignment before any grant writes.
            foreach (array_chunk($ids,100) as $chunk) {
                $users=User::query()->whereIn('id',$chunk)->orderBy('id')->lockForUpdate()->get(['id']);
                if ($users->count()!==count($chunk)) throw new RuntimeException('HF02 saved user missing.');
                $assignments=DB::table('user_access_assignments')->whereIn('user_id',$chunk)->orderBy('user_id')
                    ->lockForUpdate()->get(['user_id','access_role_id','access_level_id'])->groupBy('user_id');
                foreach ($chunk as $uid) {
                    $group=$assignments->get($uid);
                    if (!$group||$group->count()!==1) throw new RuntimeException('HF02 expected exactly one Access Matrix assignment.');
                    $a=$group->first();
                    if ((string)$a->access_role_id!==$accessRoleId||(string)($a->access_level_id??'')!==(string)($accessLevelId??'')) {
                        throw new RuntimeException('HF02 concurrent assignment mismatch; retry save.');
                    }
                }
            }
            // Missing WEB catalog entry is repaired only from the validated Matrix ON set.
            $existing=DB::table('permissions')->where('guard_name','web')->whereIn('name',$desiredNames)->pluck('name')->all();
            $now=now();
            $missing=ErpFixBugV1I01Hf02MatrixPlan::ids(array_diff($desiredNames,$existing));
            if ($missing) {
                foreach (array_chunk($missing,100) as $chunk) {
                    $stats['catalog_created']+=DB::table('permissions')->insertOrIgnore(array_map(
                        fn($name)=>['name'=>$name,'guard_name'=>'web','created_at'=>$now,'updated_at'=>$now],$chunk));
                }
            }
            $catalog=DB::table('permissions')->where('guard_name','web')->whereIn('name',$desiredNames)->get(['id','name']);
            $byName=[];
            foreach ($catalog as $p) {
                if (isset($byName[$p->name])) throw new RuntimeException('HF02 duplicate WEB permission.');
                $byName[(string)$p->name]=(string)$p->id;
            }
            if (array_diff($desiredNames,array_keys($byName))) throw new RuntimeException('HF02 WEB catalog materialization did not complete.');
            $desired=ErpFixBugV1I01Hf02MatrixPlan::ids(array_values($byName));
            $desiredRole=[];
            $mapped=trim((string)($role->spatie_role_name??''));
            if ($mapped!=='') {
                $canonical=DB::table('roles')->where('name',$mapped)->where('guard_name','web')->lockForUpdate()->get(['id','name']);
                if ($canonical->isEmpty()) {
                    $stats['catalog_created']+=DB::table('roles')->insertOrIgnore(['name'=>$mapped,'guard_name'=>'web','created_at'=>$now,'updated_at'=>$now]);
                    $canonical=DB::table('roles')->where('name',$mapped)->where('guard_name','web')->lockForUpdate()->get(['id','name']);
                }
                if ($canonical->count()!==1||(string)$canonical->first()->name!==$mapped) throw new RuntimeException('HF02 canonical WEB role is ambiguous.');
                $desiredRole=[(string)$canonical->first()->id];
                // The canonical role is an identity label, not a second permission source.
                // Existing unrelated holders keep their effective legacy rights when role
                // edges are moved to direct. No manual inventory/normalization prerequisite.
                $this->detachTargetRole($desiredRole[0],$morph,array_fill_keys($ids,true),$stats);
            }

            foreach (array_chunk($ids,100) as $chunk) {
                $direct=DB::table('model_has_permissions')->where('model_type',$morph)->whereIn('model_id',$chunk)
                    ->orderBy('model_id')->orderBy('permission_id')->lockForUpdate()->get(['model_id','permission_id'])->groupBy('model_id');
                $membership=DB::table('model_has_roles')->where('model_type',$morph)->whereIn('model_id',$chunk)
                    ->orderBy('model_id')->orderBy('role_id')->lockForUpdate()->get(['model_id','role_id'])->groupBy('model_id');
                $permInserts=[];$roleInserts=[];
                foreach ($chunk as $uid) {
                    // For an explicitly saved subject the entire business permission and
                    // role set is replaced. Old Sanctum/WEB roles cannot leak authority.
                    $pd=ErpFixBugV1I01Hf02MatrixPlan::delta($direct->get($uid,collect())->pluck('permission_id')->all(),$desired);
                    $rd=ErpFixBugV1I01Hf02MatrixPlan::delta($membership->get($uid,collect())->pluck('role_id')->all(),$desiredRole);
                    if ($pd['delete']) $stats['permissions_removed']+=DB::table('model_has_permissions')->where('model_type',$morph)
                        ->where('model_id',$uid)->whereIn('permission_id',$pd['delete'])->delete();
                    if ($rd['delete']) $stats['roles_removed']+=DB::table('model_has_roles')->where('model_type',$morph)
                        ->where('model_id',$uid)->whereIn('role_id',$rd['delete'])->delete();
                    foreach ($pd['insert'] as $pid) $permInserts[]=['permission_id'=>$pid,'model_type'=>$morph,'model_id'=>$uid];
                    foreach ($rd['insert'] as $rid) $roleInserts[]=['role_id'=>$rid,'model_type'=>$morph,'model_id'=>$uid];
                    if ($pd['insert']||$pd['delete']||$rd['insert']||$rd['delete']) $stats['changed']++;
                }
                foreach (array_chunk($permInserts,500) as $rows) {
                    $stats['permissions_added']+=DB::table('model_has_permissions')->insertOrIgnore($rows);
                }
                foreach (array_chunk($roleInserts,500) as $rows) {
                    $stats['roles_added']+=DB::table('model_has_roles')->insertOrIgnore($rows);
                }
                $this->verify($chunk,$morph,$desired,$desiredRole);
            }
            if ($desiredRole&&DB::table('role_has_permissions')->where('role_id',$desiredRole[0])->exists()) {
                throw new RuntimeException('HF02 postwrite canonical role still carries inherited permissions; retry transaction.');
            }
            // Parent transactions include the assignment or Matrix edits; invalidate
            // permission cache ONLY again after full commit, not just a nested savepoint.
            if ($stats['legacy_edges_detached']||$stats['catalog_created']) $stats['changed']=max(1,$stats['changed']);
            if ($stats['changed']) {
                DB::afterCommit(static function()use($stats,$accessRoleId,$accessLevelId) {
                    app(PermissionRegistrar::class)->forgetCachedPermissions();
                    Log::info('ERP I01-HF02 Matrix authority synchronized',[
                        'access_role_id'=>$accessRoleId,'access_level_id'=>$accessLevelId,'summary'=>$stats,
                    ]);
                });
            }
            return $stats;
        },3);
    }

    private function detachTargetRole(string $roleId,string $morph,array $subjects,array &$stats): void
    {
        $edges=DB::table('role_has_permissions as rp')->join('permissions as p','p.id','=','rp.permission_id')
            ->where('rp.role_id',$roleId)->orderBy('rp.permission_id')->lockForUpdate()
            ->get(['p.id','p.name','p.guard_name']);
        $count=DB::table('role_has_permissions')->where('role_id',$roleId)->count();
        if ($count!==$edges->count()) throw new RuntimeException('HF02 dangling role grant; database integrity review required.');
        if (!$count) return;
        $grants=[];$sensitive=false;
        foreach ($edges as $e) {
            if ($e->guard_name!=='web') throw new RuntimeException('HF02 invalid cross-guard role-permission edge.');
            $grants[]=['id'=>(string)$e->id,'name'=>(string)$e->name];
            $sensitive=$sensitive||ErpFixBugV1I01Hf02MatrixPlan::approvalSensitive((string)$e->name);
        }
        $holders=DB::table('model_has_roles')->where('role_id',$roleId)->orderBy('model_type')->orderBy('model_id')
            ->lockForUpdate()->get(['model_type','model_id']);
        foreach ($holders as $h) if ($h->model_type!==$morph) {
            throw new RuntimeException('HF02 role is shared with unsupported non-User model; no role edge changed.');
        }
        // Subjects will receive exact destination Matrix below, so no need to
        // copy their old inherited permissions. Other users must not receive any
        // new effective permission while the role's storage is normalized.
        $holderIds=ErpFixBugV1I01Hf02MatrixPlan::ids($holders->pluck('model_id')->all());
        $holderIds=array_values(array_filter($holderIds,fn($uid)=>!isset($subjects[$uid])));
        foreach (array_chunk($holderIds,100) as $chunk) {
            $existing=DB::table('model_has_permissions')->where('model_type',$morph)->whereIn('model_id',$chunk)
                ->orderBy('model_id')->orderBy('permission_id')->lockForUpdate()->get(['model_id','permission_id'])->groupBy('model_id');
            $inserts=[];$expected=[];
            foreach ($chunk as $uid) {
                $matrixNames=$sensitive?$this->approvalMatrixNames($uid):[];
                $copy=ErpFixBugV1I01Hf02MatrixPlan::inheritedCopy($grants,$matrixNames);
                $stats['legacy_approval_off_not_copied']+=count($copy['denied']);
                $direct=$existing->get($uid,collect())->pluck('permission_id')->map('strval')->all();
                // Never remove unrelated holders' preexisting direct permissions.
                $expected[$uid]=ErpFixBugV1I01Hf02MatrixPlan::ids(array_merge($direct,$copy['copy']));
                foreach (array_diff($copy['copy'],$direct) as $pid) $inserts[]=['permission_id'=>$pid,'model_type'=>$morph,'model_id'=>$uid];
            }
            foreach (array_chunk($inserts,500) as $rows) $stats['legacy_direct_copies']+=DB::table('model_has_permissions')->insertOrIgnore($rows);
            $actual=DB::table('model_has_permissions')->where('model_type',$morph)->whereIn('model_id',$chunk)
                ->get(['model_id','permission_id'])->groupBy('model_id');
            foreach ($chunk as $uid) if (ErpFixBugV1I01Hf02MatrixPlan::ids($actual->get($uid,collect())->pluck('permission_id')->all())!==$expected[$uid]) {
                throw new RuntimeException('HF02 legacy preservation verification failed; rollback.');
            }
        }
        $removed=DB::table('role_has_permissions')->where('role_id',$roleId)->delete();
        if ($removed!==$count) throw new RuntimeException('HF02 role-edge concurrent drift; rollback.');
        $stats['legacy_edges_detached']+=$removed;
    }

    private function approvalMatrixNames(string $uid): array
    {
        $u=User::query()->find($uid);
        if (!$u||!$u->is_active) return [];
        $a=UserAccessAssignment::query()->with(['role.userType','level'])->where('user_id',$uid)->limit(2)->get();
        if ($a->count()!==1||!$a->first()->role?->is_active||!$a->first()->role?->userType?->is_active
            ||($a->first()->access_level_id!==null&&!$a->first()->level?->is_active)) return [];
        return app(UserManagementService::class)->matrixPermissionNamesForUser($u);
    }

    private function verify(array $chunk,string $morph,array $desired,array $desiredRole): void
    {
        $actual=DB::table('model_has_permissions')->where('model_type',$morph)->whereIn('model_id',$chunk)
            ->get(['model_id','permission_id'])->groupBy('model_id');
        $roles=DB::table('model_has_roles')->where('model_type',$morph)->whereIn('model_id',$chunk)
            ->get(['model_id','role_id'])->groupBy('model_id');
        foreach ($chunk as $uid) {
            if (ErpFixBugV1I01Hf02MatrixPlan::ids($actual->get($uid,collect())->pluck('permission_id')->all())!==$desired
                ||ErpFixBugV1I01Hf02MatrixPlan::ids($roles->get($uid,collect())->pluck('role_id')->all())!==$desiredRole) {
                throw new RuntimeException('HF02 postwrite Matrix parity verification failed; transaction rolled back.');
            }
        }
    }

    private function ownedNames(): array
    {
        $names=['auth.me','owner_overview.sale_detail.view'];
        $columns=['permission_view','permission_create','permission_update','permission_delete'];
        foreach (DB::table('access_menus')->get($columns) as $menu) foreach ($columns as $column) {
            $value=trim((string)($menu->$column??''));
            if ($value!=='') $names[]=$value;
        }
        foreach (FundRequestV2V7I02MatrixCatalog::chamberEntitlements() as $d) {
            $names[]=(string)$d['approval_view'];$names[]=(string)$d['approval_process'];
        }
        return ErpFixBugV1I01Hf02MatrixPlan::ids($names);
    }

    // Preserve the exact I08 Purchasing approval invariant; never grant by legacy role name.
    private function assertApprovalContract(string $role,string $level,array $desired): void
    {
        $canonical=[];
        foreach (FundRequestV2V7I02MatrixCatalog::chamberEntitlements() as $chamber=>$d) {
            $canonical[$d['approval_view']]=[$chamber,'view'];$canonical[$d['approval_process']]=[$chamber,'process'];
        }
        $seen=array_fill_keys($desired,true);
        foreach ($desired as $name) {
            if (!str_starts_with($name,self::APPROVAL_PREFIX)) continue;
            if (!isset($canonical[$name])) throw new RuntimeException('HF02 non-canonical PRv2 approval grant refused.');
            [$chamber,$mode]=$canonical[$name];
            if (($role!=='ADMIN'||$level!=='DEFAULT')&&($role!=='EXECUTIVE'
                ||!\App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy::isExecutiveLevelForChamber($level,$chamber))) {
                throw new RuntimeException('HF02 cross-role/level approval grant refused.');
            }
            if ($mode==='process'&&!isset($seen[FundRequestV2V7I02MatrixCatalog::chamberEntitlements()[$chamber]['approval_view']])) {
                throw new RuntimeException('HF02 PRv2 Process requires View.');
            }
        }
        $normal=ErpV8I03Hf06ApprovalPermissionNormalizer::reconcile($desired,$desired,$role,$level);
        if (array_diff($desired,$normal)) throw new RuntimeException('HF02 approval normalizer refused requested grant.');
    }
}
