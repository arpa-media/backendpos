<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/** I06: read-only, exact-account authorization ledger. Does not authorize business decisions. */
final class ErpPermissionV1I06AuthorizationAuditCommand extends Command
{
    protected $signature = 'erp-permission:i06-audit
        {--nisj= : Exact NISJ or username of one user}
        {--out= : Optional private JSON filename}
        {--compare= : Compare to a prior private JSON filename; drift fails the command}';

    protected $description = 'I06 read-only authorization fingerprint: user, guard, direct/role permissions and Access Matrix';

    public function handle(): int
    {
        try {
            $identifier = trim((string) $this->option('nisj'));
            if ($identifier === '' || strlen($identifier) > 64) {
                throw new RuntimeException('An exact --nisj=<username or NISJ> is required.');
            }
            $matches = User::query()->where('nisj', $identifier)
                ->orWhere('username', $identifier)->limit(3)->get();
            if ($matches->count() !== 1) throw new RuntimeException('Account not found or ambiguous.');
            $user = $matches->first();
            $uid = (string) $user->getKey();
            $type = (string) $user->getMorphClass();
            $permTable = $this->permissionTableName('permissions', 'permissions');
            $roleTable = $this->permissionTableName('roles', 'roles');
            $userPerm = $this->permissionTableName('model_has_permissions', 'model_has_permissions');
            $userRole = $this->permissionTableName('model_has_roles', 'model_has_roles');
            $rolePerm = $this->permissionTableName('role_has_permissions', 'role_has_permissions');
            foreach ([$permTable, $roleTable, $userPerm, $userRole, $rolePerm,
                'user_access_assignments', 'access_roles', 'access_levels',
                'access_role_portal_permissions', 'access_role_menu_permissions'] as $table) {
                if (!Schema::hasTable($table)) throw new RuntimeException('Missing table: '.$table);
            }
            $assignments = DB::table('user_access_assignments as a')
                ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
                ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
                ->where('a.user_id', $uid)
                ->get(['a.access_role_id', 'a.access_level_id', 'r.code as role_code',
                    'l.code as level_code', 'r.is_active as role_active'])
                ->map(static fn($row): array => [
                    'access_role_id' => (string) $row->access_role_id,
                    'access_level_id' => $row->access_level_id === null ? null : (string) $row->access_level_id,
                    'role_code' => (string) $row->role_code,
                    'level_code' => (string) ($row->level_code ?? ''),
                    'role_active' => (bool) $row->role_active,
                ])->all();
            $this->stable($assignments);
            $direct = DB::table($userPerm.' as mp')
                ->join($permTable.' as p', 'p.id', '=', 'mp.permission_id')
                ->where('mp.model_id', $uid)->where('mp.model_type', $type)
                ->get(['p.id', 'p.name', 'p.guard_name'])
                ->map(static fn($row): array => ['id'=>(string)$row->id,
                    'name'=>(string)$row->name, 'guard'=>(string)$row->guard_name])->all();
            $this->stable($direct);
            $roles = DB::table($userRole.' as mr')->join($roleTable.' as r', 'r.id', '=', 'mr.role_id')
                ->where('mr.model_id', $uid)->where('mr.model_type', $type)
                ->get(['r.id','r.name','r.guard_name'])
                ->map(static fn($row): array => ['id'=>(string)$row->id,
                    'name'=>(string)$row->name,'guard'=>(string)$row->guard_name])->all();
            $this->stable($roles);
            $roleIds = array_column($roles, 'id');
            $inherited = $roleIds === [] ? [] : DB::table($rolePerm.' as rp')
                ->join($permTable.' as p', 'p.id', '=', 'rp.permission_id')
                ->whereIn('rp.role_id', $roleIds)
                ->get(['rp.role_id', 'p.id', 'p.name', 'p.guard_name'])
                ->map(static fn($row): array => ['role_id'=>(string)$row->role_id,
                    'id'=>(string)$row->id,'name'=>(string)$row->name,
                    'guard'=>(string)$row->guard_name])->all();
            $this->stable($inherited);
            $matrix = ['portals' => [], 'menus' => []];
            foreach ($assignments as $assignment) {
                $roleId = $assignment['access_role_id'];
                $levelId = $assignment['access_level_id'];
                foreach (['portals'=>'access_role_portal_permissions',
                    'menus'=>'access_role_menu_permissions'] as $key => $table) {
                    $query = DB::table($table)->where('access_role_id', $roleId);
                    // Both base-role and level-specific grants contribute to the effective plan.
                    $query->where(static function ($q) use ($levelId): void {
                        $q->whereNull('access_level_id');
                        if ($levelId !== null) $q->orWhere('access_level_id', $levelId);
                    });
                    $columns = $key === 'menus'
                        ? ['access_level_id','menu_id','can_view','can_create','can_edit','can_delete']
                        : ['access_level_id','portal_id','can_view'];
                    foreach ($query->get($columns) as $row) {
                        $item = [];
                        foreach ($columns as $col) $item[$col] = $row->$col;
                        $matrix[$key][] = $item;
                    }
                }
            }
            $this->stable($matrix['portals']);
            $this->stable($matrix['menus']);
            $evidence = [
                'account_sha256' => hash('sha256', $uid),
                'is_active' => (bool) $user->is_active,
                'default_guard' => (string) config('auth.defaults.guard'),
                'spatie_teams' => (bool) config('permission.teams', false),
                'access_assignments' => $assignments,
                'roles' => $roles,
                'direct' => $direct,
                'inherited' => $inherited,
                'matrix' => $matrix,
                'approval_permission_identities' => array_values(array_filter(array_merge($direct,$inherited),
                    static fn (array $p): bool => str_starts_with($p['name'], 'purchasing_v2.approval.chamber.'))),
            ];
            $this->stable($evidence['approval_permission_identities']);
            $digest = hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR));
            $report = ['version' => 'ERP-PERMISSION-V1-I06', 'evidence_sha256' => $digest,
                'evidence' => $evidence, 'warning' => 'Raw authorization state only; no claim that a particular document can be approved.'];
            $comparison = trim((string) $this->option('compare'));
            if ($comparison !== '') {
                $previous = json_decode((string) file_get_contents($this->safePath($comparison, true)), true, 512, JSON_THROW_ON_ERROR);
                if (($previous['version'] ?? null) !== 'ERP-PERMISSION-V1-I06') throw new RuntimeException('Comparison version mismatch.');
                $report['compare'] = ['equal' => hash_equals((string) ($previous['evidence_sha256'] ?? ''), $digest),
                    'previous_sha256' => (string) ($previous['evidence_sha256'] ?? '')];
            }
            $name = trim((string) $this->option('out'));
            if ($name !== '') {
                $target = $this->safePath($name, false);
                if (file_exists($target)) throw new RuntimeException('Output exists; overwrite is forbidden.');
                $dir = dirname($target);
                if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Cannot create private output directory.');
                $bytes = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
                $handle = @fopen($target, 'x'); // atomic create, never overwrite another audit
                if ($handle === false) throw new RuntimeException('Could not exclusively create evidence file.');
                try {
                    if (!flock($handle, LOCK_EX) || fwrite($handle, $bytes) !== strlen($bytes)) {
                        throw new RuntimeException('Could not write complete audit evidence.');
                    }
                    fflush($handle);
                } finally {
                    flock($handle, LOCK_UN);
                    fclose($handle);
                }
                @chmod($target, 0600);
                $this->info('Private evidence: '.basename($target));
            }
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (($report['compare']['equal'] ?? true) !== true) {
                $this->error('AUTHORIZATION DRIFT: compare role/permission/Matrix before rollout.');
                return self::FAILURE;
            }
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('I06 READ-ONLY AUDIT STOP: '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function permissionTableName(string $configKey, string $default): string
    {
        $value = (string) config('permission.table_names.'.$configKey, $default);
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $value)) throw new RuntimeException('Unsafe permission table name.');
        return $value;
    }

    private function stable(array &$items): void
    {
        usort($items, static fn ($a,$b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
    }

    private function safePath(string $basename, bool $mustExist): string
    {
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,90}\.json$/D', $basename)) {
            throw new RuntimeException('Use a safe .json basename, no directory traversal.');
        }
        $path = storage_path('app/private/erp-permission-v1-i06/'.$basename);
        if ($mustExist && !is_file($path)) throw new RuntimeException('Comparison file missing.');
        return $path;
    }
}
