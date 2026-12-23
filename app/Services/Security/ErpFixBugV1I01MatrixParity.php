<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\AccessRole;
use App\Models\User;
use App\Models\UserAccessAssignment;
use App\Services\UserManagementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Explicit maintenance only. No HTTP/login caller and no catalog or role membership writes. */
final class ErpFixBugV1I01MatrixParity
{
    private array $t;
    private string $morph;
    private const POS_NAMES = ['auth.me','dashboard.view','outlet.view','category.view','product.view',
        'payment_method.view','discount.view','sale.view','sale.cancel.request','customer.view','customer.create',
        'report.view','addon.view','taxes.view'];

    public function __construct(private readonly ErpPermissionV1I05MatrixReconciler $reconciler,
        private readonly UserManagementService $matrix)
    {
        if (config('permission.teams', false) || !array_key_exists('web', (array) config('auth.guards', []))) {
            throw new RuntimeException('I01 requires teams=false and canonical web guard.');
        }
        foreach (['role_pivot_key'=>'role_id','permission_pivot_key'=>'permission_id','model_morph_key'=>'model_id'] as $key=>$default) {
            if ((config('permission.column_names.'.$key) ?? $default) !== $default) throw new RuntimeException('I01 custom pivot keys unsupported.');
        }
        foreach (['permissions','roles','role_has_permissions','model_has_roles','model_has_permissions'] as $table) {
            $name = (string) config('permission.table_names.'.$table, $table);
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) || !Schema::hasTable($name)) throw new RuntimeException('I01 missing/unsafe table '.$table);
            $this->t[$table] = $name;
        }
        $this->morph = (new User())->getMorphClass();
    }

    private function q(string $key) { return DB::table($this->t[$key]); }
    private function sorted($values): array { return ErpFixBugV1I01ParityPlan::ids($values->all()); }
    private function lock($query, bool $lock) { return $lock ? $query->lockForUpdate() : $query; }

    public function inventory(): array
    {
        $owned = $this->reconciler->ownedNames();
        $out = [];
        foreach ($this->q('roles')->orderBy('name')->orderBy('id')->get() as $role) {
            $grants = $this->q('role_has_permissions')->where('role_id', $role->id)->pluck('permission_id');
            $rows = $this->q('permissions')->whereIn('id', $grants)->get(['name','guard_name']);
            $mapped = AccessRole::query()->with('userType')->where('spatie_role_name', $role->name)->get();
            $out[] = ['role_id'=>(string)$role->id, 'role'=>(string)$role->name, 'guard'=>(string)$role->guard_name,
                'matrix_roles'=>$mapped->map(fn($r)=>['code'=>$r->code,'type'=>$r->userType?->code,'active'=>(bool)$r->is_active])->all(),
                'members'=>$this->q('model_has_roles')->where('role_id',$role->id)->count(),
                'owned_web_edges'=>$rows->filter(fn($p)=>$p->guard_name==='web' && in_array($p->name,$owned,true))->count(),
                'other_edges'=>$grants->count()-$rows->filter(fn($p)=>$p->guard_name==='web' && in_array($p->name,$owned,true))->count()];
        }
        return $out;
    }

    /** Maintenance + stopped writers required; locks are additional protection, not an online migration. */
    public function assertWritable(): void
    {
        if (!app()->isDownForMaintenance()) throw new RuntimeException('I01 apply/restore requires php artisan down and stopped workers/schedulers.');
        if (DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getTablePrefix() !== '') throw new RuntimeException('I01 write requires MySQL/MariaDB without table prefix.');
        foreach (['role_has_permissions','model_has_permissions'] as $key) {
            $row = DB::selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$this->t[$key]]);
            if (strtoupper((string)($row->engine ?? '')) !== 'INNODB') throw new RuntimeException('I01 requires transactional InnoDB pivots.');
        }
    }

    public function plan(string $name, bool $lock = false): array
    {
        $roles = $this->lock($this->q('roles')->where('guard_name','web')->where('name',$name),$lock)->get();
        if ($roles->count() !== 1 || (string)$roles->first()->name !== $name) throw new RuntimeException('I01 select exact, unique WEB role name from inventory.');
        $role = $roles->first();
        $mappings = AccessRole::query()->with('userType')->where('spatie_role_name',$name)->get();
        if ($mappings->count() !== 1) throw new RuntimeException('I01 unknown/shared Matrix role; no automatic normalization.');
        $mapping = $mappings->first();
        if ((string)$mapping->spatie_role_name !== $name || !$mapping->is_active || !$mapping->userType?->is_active
            || strtoupper((string)$mapping->userType?->code) !== 'BACKOFFICE'
            || preg_match('/SQUAD|CASHIER|(^|_)POS($|_)/i',(string)$mapping->code.'_'.$name)) {
            throw new RuntimeException('I01 role is inactive, POS/legacy or unclassified; manual review required.');
        }
        $ownedNames = $this->reconciler->ownedNames();
        $permissions = $this->q('permissions')->where('guard_name','web')->whereIn('name',$ownedNames)->orderBy('id')->get(['id','name']);
        $byName = []; $byId = [];
        foreach ($permissions as $p) {
            if (isset($byName[$p->name])) throw new RuntimeException('I01 duplicate WEB permission name.');
            $byName[$p->name] = (string)$p->id;
            $byId[(string)$p->id] = (string)$p->name;
        }
        $owned = ErpFixBugV1I01ParityPlan::ids(array_values($byName));
        $allEdges = $this->sorted($this->lock($this->q('role_has_permissions')->where('role_id',$role->id),$lock)->pluck('permission_id'));
        $edgeRows = $this->q('permissions')->whereIn('id',$allEdges)->get(['id','guard_name']);
        if ($edgeRows->count() !== count($allEdges) || $edgeRows->contains(fn($p)=>$p->guard_name!=='web')) throw new RuntimeException('I01 missing/cross-guard inherited permission.');
        $edges = ErpFixBugV1I01ParityPlan::ids(array_intersect($allEdges,$owned));
        $preserved = ErpFixBugV1I01ParityPlan::ids(array_diff($allEdges,$edges));
        $members = $this->lock($this->q('model_has_roles')->where('role_id',$role->id)->orderBy('model_id'),$lock)->get(['model_id','model_type']);
        if ($members->contains(fn($m)=>$m->model_type!==$this->morph)) throw new RuntimeException('I01 non-User role member; no writes.');
        $out = [];
        foreach ($members as $m) {
            $id = (string)$m->model_id;
            $user = $this->lock(User::query()->whereKey($id),$lock)->first();
            $a = $this->lock(UserAccessAssignment::query()->with(['role.userType','level'])->where('user_id',$id),$lock)->get();
            $tag = substr(hash('sha256',$id),0,16);
            if (!$user || !$user->is_active || $a->count()!==1) throw new RuntimeException('I01 missing/inactive user or ambiguous assignment: '.$tag);
            $a = $a->first();
            if ((string)$a->access_role_id !== (string)$mapping->id || !$a->role?->is_active
                || ($a->access_level_id!==null && !$a->level?->is_active)) throw new RuntimeException('I01 legacy role/assignment mismatch: '.$tag);
            $otherRoles = $this->sorted($this->lock($this->q('model_has_roles')->where('model_type',$this->morph)->where('model_id',$id),$lock)->pluck('role_id'));
            if ($otherRoles !== [(string)$role->id]) throw new RuntimeException('I01 mixed role membership: '.$tag.'; review separately.');
            $names = $this->matrix->matrixPermissionNamesForUser($user);
            $this->reconciler->assertApprovalContract(strtoupper(trim((string)$mapping->code)), (string)($a->level?->code ?? ''), $names);
            $missing = array_diff($names,array_keys($byName));
            if ($missing) throw new RuntimeException('I01 missing/unowned Matrix WEB permissions: '.implode(', ',$missing));
            $desired = array_map(fn($n)=>$byName[$n],$names);
            $direct = $this->sorted($this->lock($this->q('model_has_permissions')->where('model_type',$this->morph)->where('model_id',$id),$lock)->pluck('permission_id'));
            $delta = ErpFixBugV1I01ParityPlan::member($direct,$desired,$owned,$edges,$preserved);
            // POS-capable Backoffice users must not lose a runtime permission or gain checkout through maintenance.
            foreach (array_merge($delta['effective_removed'],$delta['effective_added']) as $pid) {
                $pname = $byId[$pid] ?? '';
                if (($pname==='pos.checkout' && in_array($pid,$delta['effective_added'],true))
                    || (in_array('pos.checkout',$names,true) && (str_starts_with($pname,'pos.') || in_array($pname,self::POS_NAMES,true)))) {
                    throw new RuntimeException('I01 POS capability change requires separate review: '.$tag.' / '.$pname);
                }
            }
            $out[] = ['id'=>$id,'role_id'=>(string)$a->access_role_id,'level_id'=>$a->access_level_id===null?null:(string)$a->access_level_id,
                'level_code'=>(string)($a->level?->code??''),'direct'=>$direct,'desired'=>$delta['desired'],'after'=>$delta['after'],'delta'=>$delta];
        }
        return ['version'=>1,'database'=>DB::connection()->getDatabaseName(),'tables'=>$this->t,'morph'=>$this->morph,
            'role_name'=>$name,'spatie_role_id'=>(string)$role->id,'matrix_role_id'=>(string)$mapping->id,
            'matrix_role_code'=>(string)$mapping->code,'catalog'=>$byId,'edges'=>$edges,'preserved_edges'=>$preserved,'members'=>$out];
    }

    public function summary(array $plan): array
    {
        $names = fn(array $ids)=>array_map(fn($id)=>$plan['catalog'][$id]??('id:'.$id),$ids);
        return ['role'=>$plan['role_name'],'matrix_role'=>$plan['matrix_role_code'],'members'=>count($plan['members']),
            'edges_to_move'=>$names($plan['edges']),'unowned_edges_preserved'=>count($plan['preserved_edges']),
            'users'=>array_map(fn($m)=>['user_sha256'=>substr(hash('sha256',$m['id']),0,16),'level'=>$m['level_code'],
                'direct_add'=>$names($m['delta']['add']),'direct_remove'=>$names($m['delta']['remove']),
                'inherited_off'=>$names($m['delta']['inherited_off']),'effective_add'=>$names($m['delta']['effective_added']),
                'effective_remove'=>$names($m['delta']['effective_removed'])],$plan['members'])];
    }

    public function apply(array $plan): void
    {
        // Caller owns the transaction. Materialize ON before removing role edges.
        foreach ($plan['members'] as $m) {
            foreach ($m['delta']['add'] as $pid) $this->q('model_has_permissions')->insert(['model_type'=>$this->morph,'model_id'=>$m['id'],'permission_id'=>$pid]);
        }
        if ($plan['edges']) {
            $count = $this->q('role_has_permissions')->where('role_id',$plan['spatie_role_id'])->whereIn('permission_id',$plan['edges'])->delete();
            if ($count !== count($plan['edges'])) throw new RuntimeException('I01 role edge count drift.');
        }
        foreach ($plan['members'] as $m) {
            $this->reconciler->reconcile([$m['id']],$m['role_id'],$m['level_id'],
                array_map(fn($id)=>$plan['catalog'][$id],$m['desired']),false);
        }
        $actual = ErpFixBugV1I01ParityPlan::before($this->plan($plan['role_name'],true));
        if ($actual !== ErpFixBugV1I01ParityPlan::after($plan)) throw new RuntimeException('I01 postwrite verification failed; rolled back.');
    }

    public function restore(array $original): void
    {
        $actual = ErpFixBugV1I01ParityPlan::before($this->plan($original['role_name'],true));
        if ($actual !== ErpFixBugV1I01ParityPlan::after($original)) throw new RuntimeException('I01 restore refused: current role, membership, Matrix or direct permissions differ from post-apply snapshot.');
        foreach ($original['members'] as $m) {
            $remove = array_diff($m['after'],$m['direct']);
            if ($remove) $this->q('model_has_permissions')->where('model_type',$this->morph)->where('model_id',$m['id'])->whereIn('permission_id',$remove)->delete();
            foreach (array_diff($m['direct'],$m['after']) as $pid) $this->q('model_has_permissions')->insert(['model_type'=>$this->morph,'model_id'=>$m['id'],'permission_id'=>$pid]);
        }
        foreach ($original['edges'] as $pid) $this->q('role_has_permissions')->insert(['role_id'=>$original['spatie_role_id'],'permission_id'=>$pid]);
        if (ErpFixBugV1I01ParityPlan::before($this->plan($original['role_name'],true)) !== ErpFixBugV1I01ParityPlan::before($original)) throw new RuntimeException('I01 restore postwrite mismatch.');
    }
}
