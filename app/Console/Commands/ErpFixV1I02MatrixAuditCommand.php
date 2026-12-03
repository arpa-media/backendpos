<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserManagementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * ERP-FIX-V1-I02 read-only Matrix versus Spatie parity audit.
 * It never repairs a user, grants/revokes a permission or reads a token.
 * A drift is evidence to review in User Management, not an auto-sync trigger.
 */
final class ErpFixV1I02MatrixAuditCommand extends Command
{
    protected $signature = 'erp-fix:i02-matrix-audit
        {--login= : Exact username or NISJ of one user (required)}
        {--strict : Exit nonzero for any unexpected/missing grants or unknown catalog permission}';

    protected $description = 'I02 read-only Access Matrix -> Spatie parity and approval drift audit';

    public function handle(UserManagementService $management): int
    {
        try {
            $login = trim((string) $this->option('login'));
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $login)) {
                throw new RuntimeException('Exact --login=<username-or-NISJ> is required.');
            }
            // ERP-FIX-V1-I09: Sanctum authentication default is distinct from
            // the canonical business-permission guard `web`.
            if ((bool) config('permission.teams', false)
                || ! array_key_exists('web', (array) config('auth.guards', []))) {
                throw new RuntimeException('Matrix audit needs a configured Spatie web guard and teams=false; auth default may differ.');
            }
            $tables = [
                'permissions' => $this->safeSpatieName('permissions'),
                'roles' => $this->safeSpatieName('roles'),
                'model_has_permissions' => $this->safeSpatieName('model_has_permissions'),
                'model_has_roles' => $this->safeSpatieName('model_has_roles'),
                'role_has_permissions' => $this->safeSpatieName('role_has_permissions'),
            ];
            foreach (array_merge(array_values($tables), ['users', 'user_access_assignments',
                'access_roles', 'access_levels', 'access_portals', 'access_menus',
                'access_role_portal_permissions', 'access_role_menu_permissions']) as $table) {
                if (!Schema::hasTable($table)) throw new RuntimeException('Missing required table: '.$table);
            }

            $matches = User::query()->where(function ($query) use ($login): void {
                $query->where('username', $login)->orWhere('nisj', $login);
            })->limit(2)->get();
            if ($matches->count() !== 1) {
                throw new RuntimeException('Expected one existing user for exact login; found '.$matches->count().'.');
            }
            /** @var User $user */
            $user = $matches->first();
            $uid = (string) $user->getKey();
            $morph = (string) $user->getMorphClass();
            $assignments = DB::table('user_access_assignments as a')
                ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
                ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
                ->where('a.user_id', $uid)->limit(2)
                ->get(['r.code as role_code', 'r.is_active as role_active',
                    'l.code as level_code', 'l.is_active as level_active']);
            if ($assignments->count() !== 1) {
                throw new RuntimeException('User must have exactly one existing Access Matrix assignment.');
            }
            $assignment = $assignments->first();
            $desired = $management->matrixPermissionNamesForUser($user);
            $desired = array_values(array_unique(array_map('strval', $desired)));
            sort($desired, SORT_STRING);

            $p = $tables['permissions'];
            $direct = DB::table($tables['model_has_permissions'].' as mp')
                ->join($p.' as p', 'p.id', '=', 'mp.permission_id')
                ->where('mp.model_id', $uid)->where('mp.model_type', $morph)
                ->get(['p.name', 'p.guard_name']);
            $inherited = DB::table($tables['model_has_roles'].' as mr')
                ->join($tables['roles'].' as r', 'r.id', '=', 'mr.role_id')
                ->join($tables['role_has_permissions'].' as rp', 'rp.role_id', '=', 'mr.role_id')
                ->join($p.' as p', 'p.id', '=', 'rp.permission_id')
                ->where('mr.model_id', $uid)->where('mr.model_type', $morph)
                ->get(['p.name', 'p.guard_name', 'r.name as role_name', 'r.guard_name as role_guard']);
            $roleRows = DB::table($tables['model_has_roles'].' as mr')
                ->join($tables['roles'].' as r', 'r.id', '=', 'mr.role_id')
                ->where('mr.model_id', $uid)->where('mr.model_type', $morph)
                ->get(['r.name', 'r.guard_name']);

            $webNames = array_values(array_unique(array_merge(
                $direct->where('guard_name', 'web')->pluck('name')->map('strval')->all(),
                $inherited->where('guard_name', 'web')->pluck('name')->map('strval')->all()
            )));
            sort($webNames, SORT_STRING);
            $missing = array_values(array_diff($desired, $webNames));
            $extra = array_values(array_diff($webNames, $desired));
            $catalog = DB::table($p)->where('guard_name', 'web')
                ->whereIn('name', $desired)->pluck('name')->map('strval')->all();
            $unavailable = array_values(array_diff($desired, $catalog));
            $directApproval = $direct->filter(static fn ($r) => str_starts_with((string) $r->name, 'purchasing_v2.approval.chamber.'))
                ->pluck('name')->map('strval')->unique()->sort()->values()->all();
            $inheritedApproval = $inherited->filter(static fn ($r) => str_starts_with((string) $r->name, 'purchasing_v2.approval.chamber.'))
                ->pluck('name')->map('strval')->unique()->sort()->values()->all();
            $matrixApproval = array_values(array_filter($desired, static fn ($name) => str_starts_with($name, 'purchasing_v2.approval.chamber.')));

            $badGuard = $direct->filter(static fn ($r) => (string) $r->guard_name !== 'web')->count()
                + $inherited->filter(static fn ($r) => (string) $r->guard_name !== 'web'
                    || (string) $r->role_guard !== 'web')->count();
            $roleNames = $roleRows->map(static fn ($r): string => (string) $r->name.'@'.(string) $r->guard_name)->all();
            $assignmentActive = (bool) $user->is_active && (bool) $assignment->role_active
                && (bool) $assignment->level_active;
            $approvalParity = $directApproval === $matrixApproval && $inheritedApproval === [];
            $pass = $assignmentActive && $missing === [] && $extra === [] && $unavailable === []
                && $badGuard === 0 && $approvalParity;

            $report = [
                'contract' => 'ERP-FIX-V1-I02', 'mode' => 'READ_ONLY',
                'status' => $pass ? 'MATRIX_SPATIE_PARITY' : 'DRIFT_REVIEW_REQUIRED',
                'account_sha256' => hash('sha256', $uid),
                'active_assignment' => $assignmentActive,
                'role' => (string) $assignment->role_code,
                'level' => (string) $assignment->level_code,
                'spatie_roles' => $roleNames,
                'matrix_desired_count' => count($desired),
                'spatie_web_effective_count' => count($webNames),
                'missing_web_permissions' => $missing,
                'unexpected_web_permissions' => $extra,
                'missing_web_catalog_permissions' => $unavailable,
                'non_web_grant_count' => $badGuard,
                'approval_matrix_expected' => $matrixApproval,
                'approval_direct_actual' => $directApproval,
                'approval_role_inherited_actual' => $inheritedApproval,
                'approval_parity' => $approvalParity,
                'next_step' => 'Review Access Matrix and run only explicit User Management reconciliation. Do not edit Spatie pivots manually.',
                'runtime_http_verified' => false,
                'database_writes' => 0,
            ];
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (!$pass) $this->warn('MATRIX/SPATIE DRIFT: inspect before enabling cross-role permission reconciliation.');
            return (!$pass && (bool) $this->option('strict')) ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('ERP-FIX-V1-I02 READ-ONLY SAFE STOP: '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function safeSpatieName(string $key): string
    {
        $name = (string) config('permission.table_names.'.$key, $key);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) {
            throw new RuntimeException('Unsafe Spatie table name: '.$key);
        }
        return $name;
    }
}
