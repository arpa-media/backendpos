<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * I09: generic, guarded non-web legacy role-pivot preflight for canonical
 * FINANCE/REVIEWER and FINANCE/APPROVER. The operator reviews and explicitly
 * approves pivot detach BEFORE changing the Access Matrix assignment in UI.
 * No automatic reassignment, role migration, permission grant or token write.
 */
final class ErpPdFixV1I09RolePivotGuardCommand extends Command
{
    protected $signature = 'erp-pd:i09-role-guard
        {--login= : Exact username or NISJ}
        {--target= : FINANCE/REVIEWER or FINANCE/APPROVER (canonical business identity)}
        {--apply : Remove only individually approved foreign-guard role pivots}
        {--approve= : Exact SHA256 plan fingerprint from read-only preflight}
        {--drop-role-ids= : Comma-separated role IDs printed in preflight}
        {--ack-privilege-loss : Confirm possible loss of inherited role permissions}
        {--restore= : Backup basename emitted by apply; safe only before UI reassignment}
        {--ack-restore-privileges : Explicitly acknowledge restoration of prior role privileges}';

    protected $description = 'I09 read-only Finance Reviewer/Approver legacy role audit, guarded detach and recovery';

    public function handle(): int
    {
        try {
            $login = trim((string) $this->option('login'));
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $login)) {
                throw new RuntimeException('Exact --login=<username-or-NISJ> is required.');
            }
            $target = strtoupper(trim((string) $this->option('target')));
            if (!in_array($target, ['FINANCE/REVIEWER', 'FINANCE/APPROVER'], true)) {
                throw new RuntimeException('Only canonical --target=FINANCE/REVIEWER or FINANCE/APPROVER is supported. '
                    .'EXECUTIVE/FINANCE_APPROVER is NOT a synonym for FINANCE/APPROVER.');
            }
            [$targetRole, $targetLevel] = explode('/', $target, 2);
            if ((bool) config('permission.teams', false)
                || !array_key_exists('web', (array) config('auth.guards', []))) {
                throw new RuntimeException('Only Spatie teams=false and canonical web guard are supported.');
            }
            $tables = [
                'role' => $this->spatieTableName('roles'),
                'pivot' => $this->spatieTableName('model_has_roles'),
                'permission' => $this->spatieTableName('permissions'),
                'role_permission' => $this->spatieTableName('role_has_permissions'),
                'direct' => $this->spatieTableName('model_has_permissions'),
            ];
            foreach (array_merge(array_values($tables), ['users', 'access_roles', 'access_levels',
                'user_access_assignments', 'access_role_menu_permissions', 'access_role_portal_permissions']) as $name) {
                if (!Schema::hasTable($name)) throw new RuntimeException('Required table missing: '.$name);
            }
            $users = User::query()->where(static function ($q) use ($login): void {
                $q->where('username', $login)->orWhere('nisj', $login);
            })->limit(2)->get();
            if ($users->count() !== 1) throw new RuntimeException('Exact login must match one existing user.');
            /** @var User $user */
            $user = $users->first();

            $restore = trim((string) $this->option('restore'));
            if ($restore !== '') {
                if ((bool) $this->option('apply') || trim((string) $this->option('drop-role-ids')) !== '') {
                    throw new RuntimeException('Restore cannot be combined with apply/drop-role-ids.');
                }
                return $this->restore($user, $tables, $restore, $target);
            }
            $plan = $this->plan($user, $tables, $targetRole, $targetLevel);
            $this->line(json_encode([
                'contract' => 'ERP-PD-FIX-V1-I09', 'mode' => 'READ_ONLY_PREFLIGHT',
                'status' => $plan['status'], 'account_sha256' => hash('sha256', (string) $user->getKey()),
                'current_access' => $plan['assignment_labels'],
                'target_access' => $target,
                'target_spatie' => $plan['target_spatie'],
                'all_role_pivots' => $plan['roles'],
                'foreign_guard_role_ids_to_review' => $plan['foreign_ids'],
                'unowned_web_role_ids_blocking' => $plan['unowned_web_ids'],
                'orphan_role_pivot_ids_blocking' => $plan['orphans'],
                'plan_sha256' => $plan['fingerprint'],
                'next_step' => 'Review inherited permissions and possible privilege loss. After approval apply exact role IDs; then assign '.$target.' in User Management.',
                'database_writes' => 0,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            if (!$this->option('apply')) return $plan['status'] === 'BLOCKED' ? self::FAILURE : self::SUCCESS;
            if ($plan['status'] !== 'MIGRATION_REVIEW_REQUIRED') {
                throw new RuntimeException('Apply refused: no eligible isolated foreign-guard pivots or other blockers present.');
            }
            if (!$this->option('ack-privilege-loss')) {
                throw new RuntimeException('Explicit --ack-privilege-loss is required.');
            }
            if (!hash_equals($plan['fingerprint'], (string) $this->option('approve'))) {
                throw new RuntimeException('Snapshot fingerprint mismatch: rerun preflight and inspect role permissions.');
            }
            $selected = $this->parseIds((string) $this->option('drop-role-ids'));
            if ($selected !== $plan['foreign_ids']) {
                throw new RuntimeException('Must explicitly name ALL and ONLY the foreign-guard role IDs from this preflight.');
            }

            // The private backup is created before any DB mutation. If the
            // transaction fails, it remains evidence of the attempted operation.
            $backup = [
                'contract' => 'ERP-PD-FIX-V1-I09', 'target_access' => $target,
                'login_sha256' => hash('sha256', (string) $user->getKey()),
                'user_id' => (string) $user->getKey(), 'morph' => (string) $user->getMorphClass(),
                'snapshot' => $plan['snapshot'], 'drop_role_ids' => $selected,
                'role_details_before' => $plan['roles'],
                'plan_sha256' => $plan['fingerprint'],
                'expected_after' => $this->withoutRoles($plan['snapshot'], $selected),
                'created_at' => now()->toIso8601String(),
            ];
            $backupName = $this->writeBackup($backup);
            DB::transaction(function () use ($user, $tables, $plan, $selected, $targetRole, $targetLevel): void {
                // All mutation participants use this user row lock. Re-read ALL
                // pivot rows after locking; a stale plan is rejected in full.
                User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
                $locked = $this->plan($user, $tables, $targetRole, $targetLevel);
                if ($locked['fingerprint'] !== $plan['fingerprint']
                    || $locked['status'] !== 'MIGRATION_REVIEW_REQUIRED') {
                    throw new RuntimeException('Concurrent assignment/pivot/catalog change; no write.');
                }
                $affected = DB::table($tables['pivot'])->where('model_type', $user->getMorphClass())
                    ->where('model_id', $user->getKey())->whereIn('role_id', $selected)->delete();
                if ($affected !== count($selected)) throw new RuntimeException('Pivot deletion count mismatch; rolled back.');
                $after = $this->snapshot($user, $tables);
                if ($after !== $this->withoutRoles($plan['snapshot'], $selected)) {
                    throw new RuntimeException('Unexpected mutation footprint; rolled back.');
                }
            }, 3);
            $this->warn('DETACHED: foreign-guard roles explicitly removed. Matrix assignment is unchanged.');
            $this->line(json_encode([
                'contract' => 'ERP-PD-FIX-V1-I09', 'status' => 'LEGACY_PIVOTS_DETACHED',
                'backup' => $backupName, 'removed_role_ids' => $selected,
                'next_step' => 'Open User Management and assign '.$target.'. Run I02 Matrix audit and relogin. Restore ONLY before changing the assignment.',
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('ERP-PD-FIX-V1-I09 SAFE STOP: '.$e->getMessage());
            return self::FAILURE;
        }
    }

    /** @return array<string,mixed> */
    private function plan(User $user, array $tables, string $targetRole, string $targetLevel): array
    {
        $role = DB::table('access_roles')->where('code', $targetRole)->limit(2)->get(['id', 'is_active', 'spatie_role_name']);
        $level = DB::table('access_levels')->where('code', $targetLevel)->limit(2)->get(['id', 'is_active']);
        if ($role->count() !== 1 || !(bool) $role->first()->is_active
            || $level->count() !== 1 || !(bool) $level->first()->is_active) {
            throw new RuntimeException('Canonical '.$targetRole.'/'.$targetLevel.' role/level missing or inactive; do not create aliases.');
        }
        $spatieName = trim((string) $role->first()->spatie_role_name);
        // FINANCE was originally created in the Backoffice catalog with a
        // NULL spatie_role_name. V17 creates a web role only when FINANCE is
        // absent. NULL is a valid direct-Matrix-only configuration; never
        // synthesize a mapping or a new inherited role during recovery.
        $canonicalId = null;
        if ($spatieName !== '') {
            $canonical = DB::table($tables['role'])->where('name', $spatieName)->where('guard_name', 'web')
                ->limit(2)->get(['id']);
            if ($canonical->count() !== 1) throw new RuntimeException('Configured FINANCE Spatie web role missing/duplicate.');
            $canonicalId = (string) $canonical->first()->id;
        }
        $knownNames = DB::table('access_roles')->whereNotNull('spatie_role_name')
            ->pluck('spatie_role_name')->map(static fn ($s) => trim((string) $s))->filter()->unique()->all();
        $snapshot = $this->snapshot($user, $tables);
        if ($snapshot['assignment'] === null) throw new RuntimeException('User has no explicit Matrix assignment; do not synthesize one.');

        $roles = []; $foreign = []; $unowned = []; $orphans = [];
        if (count($snapshot['roles']) > 32) throw new RuntimeException('More than 32 role pivots; manual security review required.');
        foreach ($snapshot['roles'] as $roleId) {
            $r = DB::table($tables['role'])->where('id', $roleId)->first(['name', 'guard_name']);
            if (!$r) { $orphans[] = $roleId; continue; }
            $permissionCount = DB::table($tables['role_permission'])->where('role_id', $roleId)->count();
            $inheritedIds = DB::table($tables['role_permission'])->where('role_id', $roleId)
                ->pluck('permission_id')->map('strval')->sort()->values()->all();
            $mapped = in_array((string) $r->name, $knownNames, true);
            $roles[] = [ 'role_id' => $roleId, 'name' => (string) $r->name,
                'guard' => (string) $r->guard_name, 'catalog_mapped_name' => $mapped,
                'inherited_permission_count' => $permissionCount,
                'inherited_permission_ids_sha256' => hash('sha256', json_encode($inheritedIds, JSON_THROW_ON_ERROR)) ];
            if ((string) $r->guard_name !== 'web') $foreign[] = $roleId;
            elseif (!$mapped) $unowned[] = $roleId;
        }
        sort($foreign, SORT_STRING); sort($unowned, SORT_STRING); sort($orphans, SORT_STRING);
        $catalog = DB::table('access_role_menu_permissions')->where('access_role_id', $role->first()->id)
            ->where(static fn ($q) => $q->whereNull('access_level_id')->orWhere('access_level_id', $level->first()->id))
            ->orderBy('id')->get()->map(static fn ($x) => (array) $x)->all();
        $portalCatalog = DB::table('access_role_portal_permissions')->where('access_role_id', $role->first()->id)
            ->where(static fn ($q) => $q->whereNull('access_level_id')->orWhere('access_level_id', $level->first()->id))
            ->orderBy('id')->get()->map(static fn ($x) => (array) $x)->all();
        $fingerprint = hash('sha256', json_encode([
            'version' => 2, 'target' => $targetRole.'/'.$targetLevel,
            'user' => (string) $user->getKey(), 'morph' => (string) $user->getMorphClass(),
            'snapshot' => $snapshot, 'target_role_id' => (string) $role->first()->id,
            'target_level_id' => (string) $level->first()->id,
            'target_spatie_role_id' => $canonicalId,
            'role_details' => $roles, 'orphan_role_ids' => $orphans,
            'menu_grants' => $catalog, 'portal_grants' => $portalCatalog,
        ], JSON_THROW_ON_ERROR));
        return [
            'fingerprint' => $fingerprint, 'snapshot' => $snapshot,
            'status' => ($orphans !== [] || $unowned !== []) ? 'BLOCKED'
                : ($foreign !== [] ? 'MIGRATION_REVIEW_REQUIRED' : 'NO_CROSS_GUARD_BLOCKER'),
            'assignment_labels' => $this->assignmentLabels($snapshot['assignment']),
            'target_spatie' => $spatieName === '' ? 'NONE (Matrix direct-only)' : $spatieName.'@web', 'foreign_ids' => $foreign,
            'unowned_web_ids' => $unowned, 'orphans' => $orphans, 'roles' => $roles,
        ];
    }

    private function assignmentLabels(array $assignment): string
    {
        $role = DB::table('access_roles')->where('id', $assignment['access_role_id'])->value('code');
        $level = $assignment['access_level_id'] === null ? null : DB::table('access_levels')->where('id', $assignment['access_level_id'])->value('code');
        return (string) ($role ?? 'UNKNOWN').'/'.(string) ($level ?? 'NONE');
    }

    /** Immutable projection: ONLY assignment + this User morph's direct pivots. */
    private function snapshot(User $user, array $tables): array
    {
        $uid = (string) $user->getKey();
        $morph = (string) $user->getMorphClass();
        $a = DB::table('user_access_assignments')->where('user_id', $uid)->limit(2)->get([
            'id', 'access_role_id', 'access_level_id', 'assigned_by_user_id',
        ]);
        if ($a->count() > 1) throw new RuntimeException('Duplicate Matrix assignment.');
        $assignment = $a->count() ? [
            'id' => (string) $a->first()->id,
            'access_role_id' => (string) $a->first()->access_role_id,
            'access_level_id' => $a->first()->access_level_id === null ? null : (string) $a->first()->access_level_id,
            'assigned_by_user_id' => $a->first()->assigned_by_user_id === null ? null : (string) $a->first()->assigned_by_user_id,
        ] : null;
        $roles = DB::table($tables['pivot'])->where('model_type', $morph)->where('model_id', $uid)
            ->pluck('role_id')->map('strval')->all();
        $permissions = DB::table($tables['direct'])->where('model_type', $morph)->where('model_id', $uid)
            ->pluck('permission_id')->map('strval')->all();
        sort($roles, SORT_STRING); sort($permissions, SORT_STRING);
        return ['assignment' => $assignment, 'roles' => $roles, 'direct_permissions' => $permissions];
    }

    private function withoutRoles(array $snapshot, array $selected): array
    {
        $snapshot['roles'] = array_values(array_diff($snapshot['roles'], $selected));
        return $snapshot;
    }

    /** @return list<string> */
    private function parseIds(string $raw): array
    {
        if ($raw === '') return [];
        $ids = explode(',', $raw);
        foreach ($ids as $id) {
            if (!preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id)) throw new RuntimeException('Invalid role ID input.');
        }
        $unique = array_values(array_unique($ids));
        if (count($unique) !== count($ids)) throw new RuntimeException('Repeated role IDs are forbidden.');
        sort($unique, SORT_STRING);
        return $unique;
    }

    private function writeBackup(array $backup): string
    {
        $dir = storage_path('app/private/erp-pd-fix/i09');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Private backup directory cannot be created.');
        }
        if (is_link($dir)) throw new RuntimeException('Symlink backup directory refused.');
        $name = 'i09-'.bin2hex(random_bytes(12)).'.json';
        $target = $dir.DIRECTORY_SEPARATOR.$name;
        $oldUmask = umask(0077);
        try {
            $handle = fopen($target, 'x');
        } finally {
            umask($oldUmask);
        }
        if ($handle === false) throw new RuntimeException('Exclusive backup creation failed.');
        try {
            chmod($target, 0600);
            $encoded = json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (fwrite($handle, $encoded) !== strlen($encoded) || !fflush($handle)) {
                throw new RuntimeException('Incomplete backup write; no database mutation.');
            }
        } finally {
            fclose($handle);
        }
        return $name;
    }

    private function restore(User $user, array $tables, string $backupName, string $target): int
    {
        if (!preg_match('/^i09-[a-f0-9]{24}\.json$/D', $backupName)) {
            throw new RuntimeException('Restore requires exact backup basename, never an arbitrary file path.');
        }
        $path = storage_path('app/private/erp-pd-fix/i09/'.$backupName);
        if (is_link($path) || !is_file($path)) throw new RuntimeException('Private backup missing or symlink.');
        $backup = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (($backup['contract'] ?? null) !== 'ERP-PD-FIX-V1-I09'
            || ($backup['target_access'] ?? null) !== $target
            || ($backup['user_id'] ?? null) !== (string) $user->getKey()
            || ($backup['morph'] ?? null) !== (string) $user->getMorphClass()) {
            throw new RuntimeException('Backup owner or contract mismatch.');
        }
        if (!$this->option('ack-restore-privileges')) {
            throw new RuntimeException('Explicit --ack-restore-privileges is required.');
        }
        if (!hash_equals((string) $backup['plan_sha256'], (string) $this->option('approve'))) {
            throw new RuntimeException('Restore requires --approve=<original-plan-sha256>.');
        }
        $selected = $this->parseIds(implode(',', (array) ($backup['drop_role_ids'] ?? [])));
        if ($selected === [] || $backup['expected_after'] !== $this->withoutRoles($backup['snapshot'], $selected)) {
            throw new RuntimeException('Backup pivot delta is inconsistent.');
        }
        DB::transaction(function () use ($user, $tables, $backup): void {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if ($this->snapshot($user, $tables) !== $backup['expected_after']) {
                throw new RuntimeException('Restore SAFE STOP: assignment/pivots changed after detach. Never recreate old elevated roles after UI reassignment.');
            }
            foreach ($backup['drop_role_ids'] as $roleId) {
                $before = collect($backup['role_details_before'])->firstWhere('role_id', $roleId);
                $current = DB::table($tables['role'])->where('id', $roleId)->first(['name', 'guard_name']);
                if (!$before || !$current || (string) $current->name !== (string) $before['name']
                    || (string) $current->guard_name !== (string) $before['guard']
                    || (string) $current->guard_name === 'web') {
                    throw new RuntimeException('Previous legacy role identity/guard changed; restore blocked.');
                }
                $currentInherited = DB::table($tables['role_permission'])->where('role_id', $roleId)
                    ->pluck('permission_id')->map('strval')->sort()->values()->all();
                if (hash('sha256', json_encode($currentInherited, JSON_THROW_ON_ERROR))
                    !== $before['inherited_permission_ids_sha256']) {
                    throw new RuntimeException('Inherited legacy role grants changed since backup; restore blocked.');
                }
            }
            DB::table($tables['pivot'])->insert(array_map(static fn ($id) => [
                'role_id' => $id, 'model_id' => (string) $user->getKey(),
                'model_type' => (string) $user->getMorphClass(),
            ], $backup['drop_role_ids']));
            if ($this->snapshot($user, $tables) !== $backup['snapshot']) {
                throw new RuntimeException('Restore postcondition failed; rolled back.');
            }
        }, 3);
        $this->warn('RESTORED: exact legacy role pivots restored. No assignment or permission edits. Retain backup for audit.');
        return self::SUCCESS;
    }

    // Avoid overriding the public table() formatter from Illuminate\Console\Command.
    // Inherited from I07's safe repair. Never shadow Command::table().
    private function spatieTableName(string $key): string
    {
        $name = (string) config('permission.table_names.'.$key, $key);
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name)) {
            throw new RuntimeException('Unsafe Spatie table name: '.$key);
        }
        return $name;
    }
}
