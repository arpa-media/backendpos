<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserManagementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use RuntimeException;
use Throwable;

/**
 * ERP-AF-V1-I02. Deliberate, audited policy repair for ADMIN/DEFAULT HR + UM.
 * This NEVER runs on login/me, never writes approval permissions, and does
 * not change user role assignments, tokens or unrelated Access Matrix menus.
 * It updates the exact-level ADMIN/DEFAULT Matrix policy and the specified
 * user's three corresponding web direct permissions in one DB transaction.
 */
final class ErpAfV1I02AdminHrAccessCommand extends Command
{
    protected $signature = 'erp-af:i02-admin-hr
        {--nisj= : Exact NISJ for the account (required)}
        {--apply : Apply the confirmed policy and corresponding direct permissions}
        {--confirm-sha= : Exact 64-character plan_sha256 from dry-run}
        {--verify : Read-only verification of policy and user direct permissions}
        {--rollback : Restore only changes owned by the saved I02 journal}';

    protected $description = 'I02 guarded ADMIN/DEFAULT HR + User Management policy repair (no approval writes)';

    private const NAMES = ['auth.me', 'user_management.view', 'user_management.edit'];
    private const FLAG_MAP = [
        'portal' => ['can_view'],
        'menu' => ['can_view', 'can_create', 'can_edit', 'can_delete'],
    ];

    public function handle(UserManagementService $management): int
    {
        try {
            $nisj = trim((string) $this->option('nisj'));
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $nisj)) {
                throw new RuntimeException('Exact --nisj=... is mandatory (letters/digits/_/- only).');
            }
            $modes = (int) (bool) $this->option('apply') + (int) (bool) $this->option('verify')
                + (int) (bool) $this->option('rollback');
            if ($modes > 1) throw new RuntimeException('Use only one of --apply, --verify, --rollback.');
            if ((string) config('auth.defaults.guard', 'web') !== 'web'
                || (bool) config('permission.teams', false)) {
                throw new RuntimeException('STOP: unsupported guard or Spatie teams; expected default web and teams disabled.');
            }
            $this->checkSchema();
            $user = $this->findUser($nisj);
            $journal = $this->journalPath($user);
            if ((bool) $this->option('verify')) return $this->verify($user, $management, $journal);
            if ((bool) $this->option('rollback')) return $this->rollback($user, $journal);

            $plan = $this->plan($user);
            $this->line(json_encode($this->publicPlan($plan), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (!(bool) $this->option('apply')) {
                $this->info('DRY-RUN: database, approvals, sessions and Matrix are UNCHANGED.');
                return self::SUCCESS;
            }
            $confirm = strtolower(trim((string) $this->option('confirm-sha')));
            if (!preg_match('/^[a-f0-9]{64}$/D', $confirm) || !hash_equals($plan['plan_sha256'], $confirm)) {
                throw new RuntimeException('Apply refused: --confirm-sha must exactly match the CURRENT dry-run plan.');
            }
            if (is_file($journal) || is_file($journal.'.pending')) {
                throw new RuntimeException('An I02 journal/pending file exists. Run --verify or investigate before reapplying.');
            }
            if (!$this->needsChanges($plan)) {
                $this->info('ALREADY COMPLIANT: no DB changes required.');
                return self::SUCCESS;
            }
            $this->writeJournal($journal.'.pending', ['version'=>'ERP-AF-V1-I02',
                'status'=>'pending', 'nisj'=>$nisj, 'created_at'=>now()->toIso8601String(), 'plan'=>$plan]);
            try {
                DB::transaction(function () use ($user, $confirm): void {
                    User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
                    $rechecked = $this->plan($user, true);
                    if (!hash_equals($rechecked['plan_sha256'], $confirm)) {
                        throw new RuntimeException('Concurrent policy, direct-permission, role or approval drift; transaction aborted.');
                    }
                    foreach ($rechecked['rows'] as $row) {
                        $this->writePolicyRow($row);
                    }
                    $pivot = $this->spatieName('model_has_permissions');
                    foreach ($rechecked['missing_permission_ids'] as $id) {
                        $affected = DB::table($pivot)->insertOrIgnore([
                            'permission_id'=>$id, 'model_type'=>$rechecked['morph'], 'model_id'=>$rechecked['user_id'],
                        ]);
                        if ($affected !== 1) throw new RuntimeException('Concurrent direct-grant insert detected; rolling back.');
                    }
                    if ($this->approvalFingerprint($user) !== $rechecked['approval_fingerprint']) {
                        throw new RuntimeException('Approval permissions changed during transaction; rolling back.');
                    }
                }, 3);
            } catch (Throwable $e) {
                @unlink($journal.'.pending');
                throw $e;
            }
            // If a process crashes after COMMIT, the .pending journal retains
            // the complete plan for manual recovery; never overwrite it.
            if (!@rename($journal.'.pending', $journal)) {
                throw new RuntimeException('DB committed but journal rename failed. KEEP .pending, do not reapply; run --verify.');
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->info('APPLIED. Policy + direct grants updated. Run --verify; then logout-login and test HTTP endpoints.');
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('I02 SAFE STOP: '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function findUser(string $nisj): User
    {
        $users = User::query()->where('nisj', $nisj)->limit(2)->get();
        if ($users->count() !== 1 || !(bool) $users->first()->is_active) {
            throw new RuntimeException('Exact one ACTIVE user with this NISJ is required; no user created/modified.');
        }
        return $users->first();
    }

    private function checkSchema(): void
    {
        foreach (['users','user_access_assignments','access_roles','access_levels','access_portals',
            'access_menus','access_role_portal_permissions','access_role_menu_permissions',
            $this->spatieName('roles'),$this->spatieName('permissions'),
            $this->spatieName('model_has_roles'),$this->spatieName('model_has_permissions'),
            $this->spatieName('role_has_permissions')] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('Missing required table: '.$table);
        }
    }

    private function spatieName(string $key): string
    {
        $value = (string) config('permission.table_names.'.$key, $key);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $value)) {
            throw new RuntimeException('Unsafe Spatie table configuration: '.$key);
        }
        return $value;
    }

    /** @return array<string,mixed> */
    private function plan(User $user, bool $locking = false): array
    {
        $uid = (string) $user->getKey();
        $aQuery = DB::table('user_access_assignments as a')
            ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
            ->join('access_levels as l', 'l.id', '=', 'a.access_level_id')
            ->where('a.user_id', $uid);
        $assignments = $aQuery->limit(2)->get(['a.access_role_id','a.access_level_id',
            'r.code as role_code','r.spatie_role_name','r.is_active as role_active',
            'l.code as level_code','l.is_active as level_active']);
        if ($assignments->count() !== 1) throw new RuntimeException('Need exactly one existing Access Assignment.');
        $a = $assignments->first();
        if (strtoupper((string) $a->role_code) !== 'ADMIN'
            || strtoupper((string) $a->level_code) !== 'DEFAULT'
            || !(bool) $a->role_active || !(bool) $a->level_active
            || strtolower((string) $a->spatie_role_name) !== 'admin') {
            throw new RuntimeException('Access Assignment is not active ADMIN+DEFAULT with canonical admin role; no bypass allowed.');
        }
        $roleId = (string) $a->access_role_id;
        $levelId = (string) $a->access_level_id;
        $rolesTable = $this->spatieName('roles');
        $rPivot = $this->spatieName('model_has_roles');
        $roles = DB::table($rPivot.' as mr')->join($rolesTable.' as sr','sr.id','=','mr.role_id')
            ->where('mr.model_id',$uid)->where('mr.model_type',$user->getMorphClass())
            ->get(['sr.id','sr.name','sr.guard_name']);
        if ($roles->count() !== 1 || strtolower((string) $roles->first()->name) !== 'admin'
            || !in_array((string) $roles->first()->guard_name, ['web','sanctum'], true)) {
            throw new RuntimeException('Spatie role must be one admin role on web or legacy sanctum guard. No roles are reassigned.');
        }
        $portal = DB::table('access_portals')->where('code','human-resource')
            ->where('is_active',1)->limit(2)->get(['id','code']);
        if ($portal->count() !== 1) throw new RuntimeException('Canonical active Human Resource portal missing or duplicated.');
        $pid = (string) $portal->first()->id;
        $menus = [];
        foreach (['hr-dashboard'=>'/portal/human-resource/dashboard', 'hr-user-management'=>'/user-management'] as $code=>$path) {
            $list = DB::table('access_menus')->where('portal_id',$pid)
                ->where('code',$code)->where('path',$path)->where('is_active',1)->limit(2)
                ->get(['id','code','permission_view','permission_update']);
            if ($list->count() !== 1) throw new RuntimeException('Canonical active HR menu missing or duplicated: '.$code);
            $menus[$code] = $list->first();
        }
        if ((string) $menus['hr-user-management']->permission_view !== 'user_management.view'
            || (string) $menus['hr-user-management']->permission_update !== 'user_management.edit') {
            throw new RuntimeException('User Management Access Matrix menu no longer maps to canonical permissions.');
        }

        $rows = [
            $this->policyPlan('portal','access_role_portal_permissions','portal_id',$pid,
                $roleId,$levelId,['can_view'=>1],$locking),
            $this->policyPlan('menu','access_role_menu_permissions','menu_id',
                (string) $menus['hr-dashboard']->id,$roleId,$levelId,['can_view'=>1],$locking),
            $this->policyPlan('menu','access_role_menu_permissions','menu_id',
                (string) $menus['hr-user-management']->id,$roleId,$levelId,
                ['can_view'=>1,'can_edit'=>1],$locking),
        ];
        $pTable = $this->spatieName('permissions');
        $pRows = DB::table($pTable)->where('guard_name','web')->whereIn('name',self::NAMES)
            ->get(['id','name','guard_name']);
        $perms = [];
        foreach ($pRows as $p) {
            if (isset($perms[(string)$p->name])) throw new RuntimeException('Duplicate canonical web permission: '.$p->name);
            $perms[(string)$p->name] = (string)$p->id;
        }
        foreach (self::NAMES as $name) {
            if (!isset($perms[$name])) throw new RuntimeException('Missing canonical permission on web guard: '.$name.'. Run canonical permission seeder after audit.');
        }
        ksort($perms, SORT_STRING);
        $mp = $this->spatieName('model_has_permissions');
        $direct = DB::table($mp)->where('model_type',$user->getMorphClass())
            ->where('model_id',$uid)->pluck('permission_id')->map('strval')->all();
        sort($direct, SORT_STRING);
        $missing = array_values(array_diff(array_values($perms),$direct));
        sort($missing, SORT_STRING);
        $approval = $this->approvalFingerprint($user);
        $plan = [
            'user_id'=>$uid, 'nisj'=>(string)$user->nisj, 'morph'=>(string)$user->getMorphClass(),
            'role_id'=>$roleId,'level_id'=>$levelId,
            'spatie_role'=>[(string)$roles->first()->name,(string)$roles->first()->guard_name],
            'rows'=>$rows,'permission_ids'=>$perms,'direct_ids'=>$direct,
            'missing_permission_ids'=>$missing,'approval_fingerprint'=>$approval,
        ];
        $plan['plan_sha256'] = hash('sha256',json_encode($plan,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        return $plan;
    }

    /** @return array<string,mixed> */
    private function policyPlan(string $kind,string $table,string $fk,string $resourceId,
        string $roleId,string $levelId,array $required,bool $locking): array
    {
        $q = DB::table($table)->where('access_role_id',$roleId)
            ->where('access_level_id',$levelId)->where($fk,$resourceId);
        if ($locking) $q->lockForUpdate();
        $found = $q->limit(2)->get();
        if ($found->count() > 1) throw new RuntimeException('Duplicate exact-level policy rows for '.$table);
        $before = $found->count() === 1 ? $this->flags($kind,$found->first()) : null;
        $existingId = $found->count() === 1 ? (string)$found->first()->id : null;
        if ($before === null) {
            $qBase = DB::table($table)->where('access_role_id',$roleId)
                ->whereNull('access_level_id')->where($fk,$resourceId);
            if ($locking) $qBase->lockForUpdate();
            $base = $qBase->limit(2)->get();
            if ($base->count() > 1) throw new RuntimeException('Duplicate base-level policy rows for '.$table);
            $flags = $base->count() === 1 ? $this->flags($kind,$base->first()) :
                array_fill_keys(self::FLAG_MAP[$kind],0);
        } else {
            $flags = $before;
        }
        foreach ($required as $field=>$value) $flags[$field] = (int)$value;
        return [
            'table'=>$table,'kind'=>$kind,'fk'=>$fk,'resource_id'=>$resourceId,
            'role_id'=>$roleId,'level_id'=>$levelId,'existing_id'=>$existingId,
            'before'=>$before,'after'=>$flags,
        ];
    }

    private function flags(string $kind,object $row): array
    {
        $out = [];
        foreach (self::FLAG_MAP[$kind] as $field) $out[$field] = (int) ($row->$field ?? 0);
        return $out;
    }

    private function writePolicyRow(array $row): void
    {
        $where = ['access_role_id'=>$row['role_id'],'access_level_id'=>$row['level_id'],
            $row['fk']=>$row['resource_id']];
        if ($row['existing_id'] !== null) {
            if ($row['before'] === $row['after']) return;
            $affected = DB::table($row['table'])->where('id',$row['existing_id'])
                ->where($where)->update($row['after'] + ['updated_at'=>now()]);
            if ($affected !== 1) throw new RuntimeException('Existing Matrix row changed before update.');
        } else {
            // A fresh ULID is created inside the transaction. The rollback
            // journal identifies this row by its unique policy tuple.
            $id = $this->plannedRowId($row);
            DB::table($row['table'])->insert(['id'=>$id] + $where + $row['after'] +
                ['created_at'=>now(),'updated_at'=>now()]);
        }
    }

    private function plannedRowId(array $row): string
    {
        // ULID is selected at write time. Journal identifies created rows by
        // the unique role+level+resource tuple, without guessing an ID.
        return (string) Str::ulid();
    }

    private function approvalFingerprint(User $user): string
    {
        $pTable = $this->spatieName('permissions');
        $mp = $this->spatieName('model_has_permissions');
        $rp = $this->spatieName('role_has_permissions');
        $mr = $this->spatieName('model_has_roles');
        $direct = DB::table($mp.' as m')->join($pTable.' as p','p.id','=','m.permission_id')
            ->where('m.model_type',$user->getMorphClass())->where('m.model_id',$user->getKey())
            ->where('p.name','like','purchasing_v2.approval.chamber.%')
            ->orderBy('p.name')->pluck('p.name')->all();
        $inherited = DB::table($mr.' as r')->join($rp.' as rp','rp.role_id','=','r.role_id')
            ->join($pTable.' as p','p.id','=','rp.permission_id')
            ->where('r.model_type',$user->getMorphClass())->where('r.model_id',$user->getKey())
            ->where('p.name','like','purchasing_v2.approval.chamber.%')
            ->orderBy('p.name')->pluck('p.name')->all();
        return hash('sha256',json_encode([$direct,$inherited],JSON_THROW_ON_ERROR));
    }

    private function needsChanges(array $plan): bool
    {
        if ($plan['missing_permission_ids'] !== []) return true;
        foreach ($plan['rows'] as $row) {
            if ($row['before'] === null || $row['before'] !== $row['after']) return true;
        }
        return false;
    }

    private function publicPlan(array $plan): array
    {
        return [
            'version'=>'ERP-AF-V1-I02',
            'account_sha256'=>hash('sha256',$plan['user_id']),
            'role'=>'ADMIN','level'=>'DEFAULT',
            'spatie_role_guard'=>$plan['spatie_role'][1],
            'policy_changes'=>array_map(static fn($row):array=>[
                'resource'=>$row['kind'].':'.$row['resource_id'],
                'type'=>$row['before']===null ? 'ADD_EXACT_LEVEL' :
                    ($row['before']===$row['after'] ? 'UNCHANGED' : 'UPDATE_EXACT_LEVEL'),
                'before'=>$row['before'],'after'=>$row['after'],
            ],$plan['rows']),
            'web_direct_permissions_missing'=>array_keys(array_filter($plan['permission_ids'],
                static fn($id):bool=>in_array($id,$plan['missing_permission_ids'],true))),
            'approval_fingerprint_before'=>$plan['approval_fingerprint'],
            'plan_sha256'=>$plan['plan_sha256'],
            'side_effects'=>'Only ADMIN/DEFAULT HR/UM Matrix + this account direct web auth.me, user_management.view/edit. Shared policy applies to every ADMIN/DEFAULT user; existing others may need their own pivot reconcile.',
        ];
    }

    private function journalPath(User $user): string
    {
        return storage_path('app/private/erp-af-v1-i02/'.hash('sha256',(string)$user->getKey()).'.json');
    }

    private function writeJournal(string $file,array $journal): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create private I02 journal directory.');
        }
        $json = json_encode($journal,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        $fp = @fopen($file,'x');
        if ($fp === false) throw new RuntimeException('I02 journal already exists or is unwritable.');
        try {
            if (!flock($fp,LOCK_EX) || fwrite($fp,$json)!==strlen($json)) {
                throw new RuntimeException('Could not persist I02 journal.');
            }
            fflush($fp);
        } finally { flock($fp,LOCK_UN); fclose($fp); }
        @chmod($file,0600);
    }

    private function readJournal(string $file): array
    {
        $path = is_file($file) ? $file : (is_file($file.'.pending') ? $file.'.pending' : null);
        if ($path === null) throw new RuntimeException('I02 journal not found. Only journal-owned grants can be rolled back.');
        $data = json_decode((string) file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
        if (($data['version']??null)!=='ERP-AF-V1-I02'||!isset($data['plan']['plan_sha256'])) {
            throw new RuntimeException('Invalid I02 journal structure.');
        }
        return $data;
    }

    private function verify(User $user,UserManagementService $management,string $journal): int
    {
        $plan = $this->plan($user);
        $policyOk = true;
        foreach ($plan['rows'] as $r) if ($r['before']===null || $r['before']!==$r['after']) $policyOk=false;
        $grantsOk = $plan['missing_permission_ids']===[];
        $access = $management->buildSessionAccess($user,null,true);
        $hr = collect($access['portals']??[])->contains(fn($p)=>($p['code']??null)==='human-resource' && ($p['can_view']??false));
        $dash = collect($access['menus']??[])->contains(fn($m)=>($m['code']??null)==='hr-dashboard' && ($m['can_view']??false));
        $um = collect($access['menus']??[])->contains(fn($m)=>($m['code']??null)==='hr-user-management' &&
            ($m['can_view']??false) && ($m['can_edit']??false));
        $journalData = (is_file($journal)||is_file($journal.'.pending')) ? $this->readJournal($journal) : null;
        $approvalUnchanged = $journalData===null ? null :
            hash_equals((string)$journalData['plan']['approval_fingerprint'],$plan['approval_fingerprint']);
        $report = ['version'=>'ERP-AF-V1-I02','mode'=>'VERIFY','account_sha256'=>hash('sha256',(string)$user->getKey()),
            'matrix_policy_ok'=>$policyOk,'direct_permissions_ok'=>$grantsOk,
            'snapshot_hr_portal'=>$hr,'snapshot_hr_dashboard'=>$dash,'snapshot_um_view_edit'=>$um,
            'approval_unchanged_from_i02'=>$approvalUnchanged,
            'http_api_verified'=>false,'v17_membership_verified'=>false,
            'note'=>'Re-login required. Test GET /api/v1/user-management/overview and HR dashboard with Backoffice token. CLI cannot prove token/PT scope.'];
        $this->line(json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        $pass = $policyOk && $grantsOk && $hr && $dash && $um && $approvalUnchanged!==false;
        $pass ? $this->info('PASS (DB + read-only session snapshot; HTTP still requires manual verification).') :
            $this->error('FAIL: Matrix, direct grants, snapshot or approval drift.');
        return $pass ? self::SUCCESS : self::FAILURE;
    }

    private function rollback(User $user,string $journal): int
    {
        $record = $this->readJournal($journal);
        $old = $record['plan'];
        if ((string)$old['user_id']!==(string)$user->getKey() || $old['nisj']!==(string)$user->nisj) {
            throw new RuntimeException('Journal subject does not match current user.');
        }
        $current = $this->plan($user);
        if ($current['role_id']!==$old['role_id']||$current['level_id']!==$old['level_id']
            || $current['spatie_role']!==$old['spatie_role']
            || $current['permission_ids']!==$old['permission_ids']
            || !hash_equals($current['approval_fingerprint'],$old['approval_fingerprint'])) {
            throw new RuntimeException('Identity, canonical permissions or approval grants drifted. Refuse rollback.');
        }
        foreach ($old['rows'] as $oldRow) {
            $matches = array_filter($current['rows'],static fn($r)=>$r['table']===$oldRow['table']
                && $r['resource_id']===$oldRow['resource_id']);
            $now = reset($matches);
            if (!$now || $now['before']!==$oldRow['after']) {
                throw new RuntimeException('Scoped policy differs from I02 expected state; refuse destructive rollback.');
            }
            if ($oldRow['existing_id']!==null && $now['existing_id']!==$oldRow['existing_id']) {
                throw new RuntimeException('Existing policy row identity drift.');
            }
        }
        foreach ($old['missing_permission_ids'] as $pid) {
            if (!in_array($pid,$current['direct_ids'],true)) {
                throw new RuntimeException('Journal-owned direct pivot already disappeared; refuse rollback.');
            }
        }
        DB::transaction(function () use ($user,$old):void {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $again = $this->plan($user,true);
            foreach ($old['rows'] as $oldRow) {
                $matching = array_values(array_filter($again['rows'],static fn($r)=>
                    $r['table']===$oldRow['table']&&$r['resource_id']===$oldRow['resource_id']));
                if (count($matching)!==1 || $matching[0]['before']!==$oldRow['after']) {
                    throw new RuntimeException('Concurrent Matrix change; rollback cancelled.');
                }
            }
            if ($again['approval_fingerprint']!==$old['approval_fingerprint']) {
                throw new RuntimeException('Concurrent approval change; rollback cancelled.');
            }
            foreach (array_reverse($old['rows']) as $r) {
                $where=['access_role_id'=>$r['role_id'],'access_level_id'=>$r['level_id'],
                    $r['fk']=>$r['resource_id']];
                if ($r['existing_id']===null) {
                    $affected=DB::table($r['table'])->where($where)->where($r['after'])->delete();
                } elseif ($r['before']!==$r['after']) {
                    $affected=DB::table($r['table'])->where('id',$r['existing_id'])
                        ->where($where)->where($r['after'])->update($r['before']+['updated_at'=>now()]);
                } else { $affected=1; }
                if ($affected!==1) throw new RuntimeException('Policy rollback ownership conflict.');
            }
            $pivot = $this->spatieName('model_has_permissions');
            foreach ($old['missing_permission_ids'] as $id) {
                $deleted = DB::table($pivot)->where('permission_id',$id)
                    ->where('model_type',$old['morph'])->where('model_id',$old['user_id'])->delete();
                if ($deleted!==1) throw new RuntimeException('Journal-owned pivot rollback conflict.');
            }
        },3);
        $path=is_file($journal)?$journal:$journal.'.pending';
        $archive=$journal.'.rolledback';
        if (is_file($archive) || !@rename($path,$archive)) {
            $this->warn('DB rolled back, but journal rename failed; manually preserve and reconcile journal.');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->info('ROLLED BACK I02-owned policy and direct grants only; no approvals, role or tokens changed.');
        return self::SUCCESS;
    }
}
