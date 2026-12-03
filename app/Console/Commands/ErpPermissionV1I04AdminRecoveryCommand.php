<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserManagementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * ERP-PERMISSION-V1-I04: guarded, operator-driven reconciliation of web direct
 * grants from the existing effective Access Matrix for ADMIN/DEFAULT users.
 * Not called from login/me; never alters roles, role permissions, approval,
 * Access Matrix, session tokens, or other users. No account ID hardcoded.
 */
final class ErpPermissionV1I04AdminRecoveryCommand extends Command
{
    protected $signature = 'erp-permission:i04-admin-recover
        {--nisj= : Exact, unique user NISJ or username}
        {--scope=critical : critical or navigation (exclude approval grants)}
        {--apply : Explicitly insert only missing canonical web direct grants}
        {--confirm-sha= : SHA256 shown by dry-run; mandatory for apply/rollback}
        {--verify : Verify persisted recovery journal without changes}
        {--rollback : Remove only grants inserted by this I04 journal}';

    protected $description = 'ERP Permission I04 guarded ADMIN/DEFAULT Access Matrix reconciliation';

    public function handle(UserManagementService $management): int
    {
        try {
            $identity = trim((string) $this->option('nisj'));
            $scope = trim((string) $this->option('scope'));
            if ($identity === '' || strlen($identity) > 64 || !in_array($scope, ['critical', 'navigation'], true)) {
                throw new \RuntimeException('Provide --nisj=<exact identifier> and --scope=critical|navigation.');
            }
            $modes = (int) (bool) $this->option('apply') + (int) (bool) $this->option('verify') + (int) (bool) $this->option('rollback');
            if ($modes > 1) throw new \RuntimeException('Select at most one of --apply, --verify, --rollback.');
            if ((string) config('auth.defaults.guard', 'web') !== 'web' || (bool) config('permission.teams', false)) {
                throw new \RuntimeException('Unsupported configuration: default Spatie guard must be web; teams must be disabled.');
            }
            if (! $this->i03Ready()) throw new \RuntimeException('I03 read-only session fix not detected; apply and verify I03 first.');
            $user = $this->lookup($identity);
            $journal = $this->journalPath((string) $user->getKey(), $scope);
            $confirm = strtolower(trim((string) $this->option('confirm-sha')));
            if ((bool) $this->option('verify')) return $this->verify($user, $scope, $journal, $management);
            if ((bool) $this->option('rollback')) return $this->rollback($user, $scope, $journal, $management, $confirm);

            $plan = $this->plan($user, $scope, $management);
            $this->line(json_encode($this->publicPlan($plan), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (!(bool) $this->option('apply')) {
                $this->info('DRY RUN ONLY: no database or journal files modified.');
                return self::SUCCESS;
            }
            if (!preg_match('/^[a-f0-9]{64}$/', $confirm) || $confirm !== $plan['plan_sha256']) {
                throw new \RuntimeException('Apply denied: --confirm-sha does not match current dry-run plan.');
            }
            if (file_exists($journal) || file_exists($journal.'.pending')) {
                throw new \RuntimeException('Existing I04 journal/pending state: verify/rollback or investigate before applying again.');
            }
            if ($plan['missing_ids'] === []) {
                $this->info('ALREADY COMPLIANT: no grant to insert; no journal created.');
                return self::SUCCESS;
            }
            $this->apply($user, $scope, $management, $confirm, $journal);
            $this->info('APPLIED: only eligible web direct permission IDs inserted. Journal saved; run --verify and HTTP regression tests.');
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('I04 SAFE STOP: '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function i03Ready(): bool
    {
        // Ensure deployed I03 snapshot code, not just a stale package file.
        $method = new \ReflectionMethod(UserManagementService::class, 'buildSessionAccess');
        return $method->getNumberOfParameters() >= 3 && $method->getParameters()[2]->getName() === 'readOnly';
    }

    private function lookup(string $identity): User
    {
        $matches = User::query()->where('nisj', $identity)->orWhere('username', $identity)->limit(3)->get();
        if ($matches->count() !== 1) throw new \RuntimeException('Account not found or ambiguous; no changes made.');
        return $matches->first();
    }

    private function rolePivot(): string { return (string) config('permission.table_names.model_has_roles', 'model_has_roles'); }
    private function permissionPivot(): string { return (string) config('permission.table_names.model_has_permissions', 'model_has_permissions'); }

    private function plan(User $user, string $scope, UserManagementService $management): array
    {
        if (! (bool) $user->is_active) throw new \RuntimeException('Inactive account is ineligible.');
        $uid = (string) $user->getKey();
        $type = (string) $user->getMorphClass();
        $roles = DB::table($this->rolePivot())->join('roles', 'roles.id', '=', $this->rolePivot().'.role_id')
            ->where($this->rolePivot().'.model_type', $type)->where($this->rolePivot().'.model_id', $uid)
            ->orderBy('roles.id')->get(['roles.id','roles.name','roles.guard_name'])
            ->map(static fn ($r): array => ['id'=>(string)$r->id,'name'=>(string)$r->name,'guard'=>(string)$r->guard_name])->all();
        if ($roles === [] || collect($roles)->contains(static fn (array $r): bool =>
            $r['name'] !== 'admin' || !in_array($r['guard'], ['web','sanctum'], true))) {
            throw new \RuntimeException('Spatie role is not exclusively admin/web or admin/sanctum; manual role audit required.');
        }
        $assignment = DB::table('user_access_assignments')
            ->join('access_roles', 'access_roles.id', '=', 'user_access_assignments.access_role_id')
            ->leftJoin('access_levels', 'access_levels.id', '=', 'user_access_assignments.access_level_id')
            ->where('user_access_assignments.user_id', $uid)
            ->get(['user_access_assignments.id','user_access_assignments.access_role_id',
                'user_access_assignments.access_level_id','access_roles.code AS role_code',
                'access_roles.spatie_role_name','access_roles.is_active AS role_active',
                'access_levels.code AS level_code']);
        if ($assignment->count() !== 1 || $assignment->first()->role_code !== 'ADMIN'
            || $assignment->first()->level_code !== 'DEFAULT'
            || strtolower((string) $assignment->first()->spatie_role_name) !== 'admin'
            || ! (bool) $assignment->first()->role_active) {
            throw new \RuntimeException('Effective Access Assignment is not active ADMIN+DEFAULT; do not fabricate it.');
        }
        $access = $management->buildSessionAccess($user, null, true);
        if ((string) data_get($access, 'role.code') !== 'ADMIN' || (string) data_get($access, 'level.code') !== 'DEFAULT') {
            throw new \RuntimeException('Read-only effective snapshot disagrees with database assignment.');
        }
        $portals = collect($access['portals'] ?? []);
        $menus = collect($access['menus'] ?? []);
        $hr = $portals->filter(static fn ($p): bool => (string)($p['code'] ?? '') === 'human-resource');
        $dash = $menus->filter(static fn ($m): bool => ($m['code'] ?? '') === 'hr-dashboard'
            && ($m['portal_code'] ?? '') === 'human-resource');
        $um = $menus->filter(static fn ($m): bool => ($m['code'] ?? '') === 'hr-user-management'
            && ($m['portal_code'] ?? '') === 'human-resource' && ($m['path'] ?? '') === '/user-management');
        if ($hr->count() !== 1 || $dash->count() !== 1 || $um->count() !== 1
            || !$hr->first()['can_view'] || !$dash->first()['can_view'] || !$um->first()['can_view']) {
            throw new \RuntimeException('Human Resource / User Management denied or missing in effective Matrix; cannot override denial.');
        }
        if (($um->first()['permission_view'] ?? null) !== 'user_management.view'
            || ($um->first()['permission_update'] ?? null) !== 'user_management.edit') {
            throw new \RuntimeException('User Management menu permission metadata differs from baseline.');
        }
        if (!$this->routeHas('GET', 'api/v1/human-resource/dashboard', ['auth:sanctum','permission:auth.me'])
            || !$this->routeHas('GET', 'api/v1/user-management/overview', ['auth:sanctum','permission:user_management.view'])
            || !$this->routeHas('PUT', 'api/v1/user-management/users/{userId}/access',
                ['auth:sanctum','permission:user_management.view','permission:user_management.edit'])) {
            throw new \RuntimeException('Route protection changed; update proof rather than granting blind access.');
        }
        $names = ['auth.me','user_management.view'];
        if ((bool) $um->first()['can_edit']) $names[] = 'user_management.edit';
        $excluded = [];
        if ($scope === 'navigation') {
            foreach ($menus as $menu) {
                foreach (['can_view'=>'permission_view','can_create'=>'permission_create',
                    'can_edit'=>'permission_update','can_delete'=>'permission_delete'] as $flag => $column) {
                    $name = trim((string) ($menu[$column] ?? ''));
                    if (!$name || !($menu[$flag] ?? false)) continue;
                    if ($this->isSensitive($name)) { $excluded[] = $name; continue; }
                    $names[] = $name;
                }
            }
        }
        $names = array_values(array_unique($names)); sort($names);
        $excluded = array_values(array_unique($excluded)); sort($excluded);
        $catalog = DB::table((string)config('permission.table_names.permissions', 'permissions'))
            ->where('guard_name', 'web')->whereIn('name', $names)
            ->get(['id','name'])->mapWithKeys(static fn ($r): array => [(string)$r->name => (string)$r->id])->all();
        $missingCatalog = array_values(array_diff($names, array_keys($catalog)));
        if ($missingCatalog !== []) throw new \RuntimeException('Required web permission catalog rows absent: '.implode(', ', $missingCatalog));
        ksort($catalog);
        $directIds = DB::table($this->permissionPivot())->where('model_type',$type)->where('model_id',$uid)
            ->pluck('permission_id')->map(static fn ($id): string => (string)$id)->unique()->sort()->values()->all();
        $missingIds = array_values(array_diff(array_values($catalog),$directIds)); sort($missingIds);
        $policy = ['subject'=>$uid,'scope'=>$scope,'assignment'=>[ (string)$assignment->first()->id,
            (string)$assignment->first()->access_role_id,(string)$assignment->first()->access_level_id ],
            'roles'=>$roles,'portals'=>$access['portals']??[],'menus'=>$access['menus']??[],
            'catalog'=>$catalog, 'excluded'=>$excluded];
        $policyHash = hash('sha256', json_encode($policy, JSON_THROW_ON_ERROR));
        $fingerprint = hash('sha256', json_encode([$policyHash,$directIds,$names,$missingIds], JSON_THROW_ON_ERROR));
        return ['user_id'=>$uid,'username'=>(string)$user->username,'nisj'=>(string)$user->nisj,
            'scope'=>$scope,'roles'=>$roles,'role_guard_warning'=>collect($roles)->contains(static fn($r):bool=>$r['guard']==='sanctum'),
            'desired_names'=>$names,'missing_names'=>array_values(array_filter($names, static fn ($n): bool => in_array($catalog[$n],$missingIds,true))),
            'excluded_sensitive_names'=>$excluded,'catalog'=>$catalog,'direct_before'=>$directIds,
            'missing_ids'=>$missingIds,'policy_sha256'=>$policyHash,'plan_sha256'=>$fingerprint];
    }

    private function isSensitive(string $name): bool
    {
        return str_starts_with($name, 'purchasing_v2.')
            || (bool)preg_match('/(?:^|[._-])(?:approval|approvals|approve|approver|override|decide|decision|reimburse|fund_request|fundrequest|self_approval|verify|verification|review|validate|authorize|authorization|disburse|settle|signoff|process|reject|finalize)(?:$|[._-])/i',$name);
    }

    private function routeHas(string $method, string $uri, array $required): bool
    {
        $routes = collect(Route::getRoutes())->filter(static fn ($r): bool => trim($r->uri(),'/') === $uri
            && in_array($method,$r->methods(),true));
        if ($routes->count() !== 1) return false;
        $middlewares = array_map('strval',$routes->first()->gatherMiddleware());
        return count(array_diff($required,$middlewares)) === 0;
    }

    private function publicPlan(array $plan): array
    {
        return ['version'=>'ERP-PERMISSION-V1-I04','user_id'=>$plan['user_id'],
            'nisj'=>$plan['nisj'],'scope'=>$plan['scope'], 'roles'=>$plan['roles'],
            'role_guard_warning'=>$plan['role_guard_warning'],
            'desired_count'=>count($plan['desired_names']), 'missing_count'=>count($plan['missing_ids']),
            'missing_names'=>$plan['missing_names'],'excluded_sensitive_names'=>$plan['excluded_sensitive_names'],
            'policy_sha256'=>$plan['policy_sha256'], 'plan_sha256'=>$plan['plan_sha256'],
            'note'=>'Only missing direct web permissions may be INSERTed. No Spatie role or approval mutation.'];
    }

    private function journalPath(string $uid, string $scope): string
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/',$uid)) throw new \RuntimeException('Unsafe user ID.');
        return storage_path('app/private/erp-permission-v1-i04/'.$uid.'-'.$scope.'.json');
    }

    private function saveExclusive(string $file, array $data): void
    {
        $directory=dirname($file);
        if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory))
            throw new \RuntimeException('Cannot create private I04 audit journal directory.');
        $handle = fopen($file,'x');
        if ($handle === false) throw new \RuntimeException('Journal already exists or is unwritable.');
        try {
            @chmod($file,0600);
            $payload = json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            if (fwrite($handle,$payload."\n") !== strlen($payload)+1 || !fflush($handle))
                throw new \RuntimeException('Unable to persist recovery journal.');
        } finally { fclose($handle); }
    }

    private function apply(User $user, string $scope, UserManagementService $management, string $confirm, string $journal): void
    {
        $pending=$journal.'.pending';
        $inserted=[];
        DB::transaction(function () use ($user,$scope,$management,$confirm,$pending,$journal,&$inserted): void {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $plan=$this->plan($locked,$scope,$management);
            if ($plan['plan_sha256'] !== $confirm) throw new \RuntimeException('Plan changed while acquiring lock; run dry-run again.');
            if (file_exists($journal) || file_exists($pending)) throw new \RuntimeException('Journal collision; no data changed.');
            $inserted=$plan['missing_ids'];
            $this->saveExclusive($pending,['version'=>'ERP-PERMISSION-V1-I04','state'=>'PREPARED',
                'user_id'=>$plan['user_id'],'scope'=>$scope,'plan_sha256'=>$confirm,
                'policy_sha256'=>$plan['policy_sha256'],'direct_before'=>$plan['direct_before'],
                'inserted_ids'=>$inserted,'desired_names'=>$plan['desired_names'],
                'roles_before'=>$plan['roles'],'created_at'=>now()->toIso8601String()]);
            foreach ($inserted as $permissionId) {
                DB::table($this->permissionPivot())->insert(['permission_id'=>$permissionId,
                    'model_type'=>$locked->getMorphClass(),'model_id'=>(string)$locked->getKey()]);
            }
        }, 1);
        // PREPARED journal survives power loss: inspect it manually if finalization fails.
        $payload=json_decode((string) file_get_contents($pending),true,512,JSON_THROW_ON_ERROR);
        $payload['state']='APPLIED';
        $tmp=$journal.'.finalizing';
        $this->saveExclusive($tmp,$payload);
        if (!rename($tmp,$journal)) throw new \RuntimeException('DB committed but journal finalization failed; do not reapply; inspect pending journal.');
        @unlink($pending);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function loadJournal(string $path, string $uid, string $scope): array
    {
        if (!is_file($path)) throw new \RuntimeException('No APPLIED journal; if .pending exists, investigate safely before retrying.');
        $j=json_decode((string)file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
        if (($j['state']??'')!=='APPLIED'||($j['version']??'')!=='ERP-PERMISSION-V1-I04'
            ||($j['user_id']??'')!==$uid||($j['scope']??'')!==$scope) {
            throw new \RuntimeException('Journal identity/state mismatch.');
        }
        return $j;
    }

    private function validateJournal(User $user, string $scope, UserManagementService $management, array $j): array
    {
        $current=$this->plan($user,$scope,$management);
        $before=array_values(array_unique(array_map('strval',$j['direct_before']??[])));
        $inserted=array_values(array_unique(array_map('strval',$j['inserted_ids']??[])));
        $expected=array_values(array_unique(array_merge($before,$inserted))); sort($expected);
        $currentIds=$current['direct_before']; sort($currentIds);
        if (($current['policy_sha256']??'')!==($j['policy_sha256']??'')
            ||$current['roles']!==($j['roles_before']??null)
            ||$currentIds!==$expected || array_intersect($inserted,$before)!==[]) {
            throw new \RuntimeException('Role/Matrix/permission drift since apply; refuse automatic rollback.');
        }
        return ['current'=>$current, 'inserted_ids'=>$inserted];
    }

    private function verify(User $user, string $scope, string $journal, UserManagementService $management): int
    {
        $j=$this->loadJournal($journal,(string)$user->getKey(),$scope);
        $this->validateJournal($user,$scope,$management,$j);
        $this->line(json_encode(['verify'=>'OK','user_id'=>(string)$user->getKey(),
            'inserted_ids'=>$j['inserted_ids'],'rollback_confirm_sha'=>$j['plan_sha256']], JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }

    private function rollback(User $user,string $scope,string $journal,UserManagementService $management,string $confirm): int
    {
        $j=$this->loadJournal($journal,(string)$user->getKey(),$scope);
        if (!preg_match('/^[a-f0-9]{64}$/',$confirm)||$confirm!==($j['plan_sha256']??null))
            throw new \RuntimeException('Rollback requires --confirm-sha from the original applied journal.');
        DB::transaction(function () use($user,$scope,$management,$j):void {
            $locked=User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $this->validateJournal($locked,$scope,$management,$j);
            DB::table($this->permissionPivot())->where('model_type',$locked->getMorphClass())
                ->where('model_id',(string)$locked->getKey())->whereIn('permission_id',$j['inserted_ids'])->delete();
        },1);
        $archived=$journal.'.rolled-back-'.date('YmdHis');
        if (!rename($journal,$archived)) throw new \RuntimeException('Rollback DB committed but journal archival failed; manually verify before retrying.');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->info('ROLLBACK OK: removed ONLY I04-owned direct grants; previous pivots untouched.');
        return self::SUCCESS;
    }
}
