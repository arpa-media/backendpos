<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\UserManagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * ERP-PD-FIX-V1-I18: guarded, operator-approved Matrix reassignment.
 * Existing I09 CLI / I10 read-only endpoint remain unchanged. No automatic
 * role migration at login or in normal PUT /users/{id}/access.
 */
final class ErpPdFixV1I18GuardedReassignmentController extends Controller
{
    public function preflight(Request $request, string $userId, UserManagementService $management)
    {
        [$actor, $subject, $target] = $this->authorizeTarget($request, $userId, $management);
        $plan = $this->plan($actor, $subject, $target);

        return ApiResponse::ok($this->publicPlan($plan), 'I18 guarded reassignment preflight (read-only)');
    }

    public function apply(Request $request, string $userId, UserManagementService $management)
    {
        [$actor, $subject, $target] = $this->authorizeTarget($request, $userId, $management);
        $approval = $request->validate([
            'plan_sha256' => ['required', 'string', 'size:64'],
            'foreign_role_ids' => ['required', 'array', 'min:1', 'max:32'],
            'foreign_role_ids.*' => ['required', 'string', 'max:80'],
            'confirmation' => ['required', 'string', 'in:MIGRATE'],
            'ack_privilege_loss' => ['required', 'accepted'],
        ]);
        if ((string) $actor->getKey() === (string) $subject->getKey()) {
            throw ValidationException::withMessages(['user_id' => ['Migrasi role sendiri tidak diizinkan (risiko lockout). Gunakan administrator lain.']]);
        }

        $roleIds = array_map('strval', $approval['foreign_role_ids']);
        $uniqueIds = array_values(array_unique($roleIds));
        sort($uniqueIds, SORT_STRING);
        if (count($uniqueIds) !== count($roleIds)) {
            throw ValidationException::withMessages(['foreign_role_ids' => ['Role ID duplikat tidak diterima.']]);
        }

        // The actor cannot be the subject. Hydrate the actor response before
        // committing, so a post-commit session read cannot make an already
        // successful reassignment appear to have failed to the operator.
        $actorSession = $management->currentSessionSnapshot($actor);

        $result = DB::transaction(function () use ($actor, $subject, $target, $management, $approval, $uniqueIds) {
            User::query()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();
            DB::table('user_access_assignments')->where('user_id', (string) $subject->getKey())->lockForUpdate()->get();
            $plan = $this->plan($actor, $subject, $target);
            if ($plan['status'] !== 'MIGRATION_REVIEW_REQUIRED'
                || !hash_equals($plan['plan_sha256'], (string) $approval['plan_sha256'])
                || $uniqueIds !== $plan['foreign']) {
                throw ValidationException::withMessages([
                    'plan_sha256' => ['Preflight sudah berubah / scope tidak sesuai; tidak ada perubahan. Periksa ulang role dan permission.'],
                ]);
            }

            // Back up assignment + all role/direct pivots before any DB write;
            // file is private evidence, not an instruction to auto-restore elevated roles.
            $backupName = $this->writePrivateBackup([
                'contract' => 'ERP-PD-FIX-V1-I18',
                'subject_sha256' => hash('sha256', (string) $subject->getKey()),
                'actor_sha256' => hash('sha256', (string) $actor->getKey()),
                'target' => $plan['target'], 'plan_sha256' => $plan['plan_sha256'],
                'snapshot' => $plan['snapshot'], 'roles' => $plan['roles'],
                'approved_foreign_role_ids' => $uniqueIds,
                'created_at' => now()->toIso8601String(),
            ]);

            $rolePivot = $this->table('model_has_roles');
            $deleted = DB::table($rolePivot)
                ->where('model_type', (string) $subject->getMorphClass())
                ->where('model_id', (string) $subject->getKey())
                ->whereIn('role_id', $uniqueIds)->delete();
            if ($deleted !== count($uniqueIds)) {
                throw new RuntimeException('Jumlah role legacy berbeda dari preflight; transaksi dibatalkan.');
            }

            // Reuse the canonical single-user edit including its Matrix writer,
            // HR wiring and actor privilege checks. Both nested transactions
            // participate in this outer transaction; failures roll all DB writes back.
            $sync = $management->updateUserAssignment($actor, $subject,
                $target['role_id'], $target['level_id']);
            $remaining = DB::table($rolePivot)
                ->where('model_type', (string) $subject->getMorphClass())
                ->where('model_id', (string) $subject->getKey())
                ->whereIn('role_id', $uniqueIds)->count();
            if ($remaining !== 0) throw new RuntimeException('Role legacy terpasang ulang saat commit; transaksi dibatalkan.');

            return ['sync' => $sync, 'backup' => $backupName, 'removed_count' => $deleted];
        }, 1);

        return ApiResponse::ok([
            'contract' => 'ERP-PD-FIX-V1-I18', 'status' => 'REASSIGNED',
            'user_access' => ['access_role_id' => $target['role_id'], 'access_level_id' => $target['level_id']],
            'subject_access' => $result['sync']['access'] ?? null,
            'subject_permissions' => $result['sync']['permissions'] ?? [],
            'current_actor_session' => $actorSession,
            'private_backup' => $result['backup'], 'removed_foreign_role_count' => $result['removed_count'],
        ], 'Cross-guard migration dan Matrix role/level berhasil disimpan secara atomik.');
    }

    /** @return array{0:User,1:User,2:array{role_id:string,level_id:?string,role_code:string,level_code:string,spatie_role:?string}} */
    private function authorizeTarget(Request $request, string $userId, UserManagementService $management): array
    {
        $input = $request->validate([
            'access_role_id' => ['required', 'string', 'max:80'],
            'access_level_id' => ['nullable', 'string', 'max:80'],
        ]);
        if ((bool) config('permission.teams', false)
            || !array_key_exists('web', (array) config('auth.guards', []))) {
            throw new RuntimeException('I18 hanya mendukung canonical Spatie guard web, teams=false.');
        }
        foreach (['users', 'user_access_assignments', 'access_roles', 'access_levels',
            $this->table('roles'), $this->table('model_has_roles'), $this->table('role_has_permissions'),
            $this->table('model_has_permissions'), 'access_role_menu_permissions',
            'access_role_portal_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('Tabel role/access tidak tersedia: '.$table);
        }
        /** @var User $actor */
        $actor = $request->user();
        if (!DB::table('user_access_assignments')->where('user_id', (string) $actor->getKey())->exists()) {
            throw ValidationException::withMessages(['actor' => ['Actor tidak memiliki assignment Matrix; preflight tidak boleh membuatnya.']]);
        }
        /** @var User $subject */
        $subject = User::query()->findOrFail($userId);
        $role = DB::table('access_roles')->where('id', (string) $input['access_role_id'])
            ->first(['id', 'code', 'is_active', 'spatie_role_name']);
        $levelId = isset($input['access_level_id']) && trim((string) $input['access_level_id']) !== ''
            ? (string) $input['access_level_id'] : null;
        $level = $levelId === null ? null : DB::table('access_levels')->where('id', $levelId)
            ->first(['id', 'code', 'is_active']);
        if (!$role || !(bool) $role->is_active || ($levelId !== null && (!$level || !(bool) $level->is_active))) {
            throw ValidationException::withMessages(['access_role_id' => ['Role/Level target tidak ada atau tidak aktif.']]);
        }
        $management->assertActorCanAssignAccess($actor, (string) $role->id, $levelId);
        // The existing UM edit permission allows delegated administrators;
        // destructive legacy-role migration additionally requires canonical
        // ADMIN/DEFAULT (never a stale admin@sanctum or admin.access role).
        $actorMatrix = DB::table('user_access_assignments as ua')
            ->join('access_roles as ar', 'ar.id', '=', 'ua.access_role_id')
            ->leftJoin('access_levels as al', 'al.id', '=', 'ua.access_level_id')
            ->where('ua.user_id', (string) $actor->getKey())
            ->first(['ar.code as role_code', 'al.code as level_code']);
        if (strtoupper((string) ($actorMatrix->role_code ?? '')) !== 'ADMIN'
            || strtoupper((string) ($actorMatrix->level_code ?? '')) !== 'DEFAULT') {
            throw ValidationException::withMessages([
                'actor' => ['Migrasi role lintas guard hanya boleh dilakukan actor dengan Matrix ADMIN/DEFAULT.'],
            ]);
        }
        return [$actor, $subject, [
            'role_id' => (string) $role->id, 'level_id' => $levelId,
            'role_code' => strtoupper(trim((string) $role->code)),
            'level_code' => $level ? strtoupper(trim((string) $level->code)) : 'NONE',
            'spatie_role' => $role->spatie_role_name ? trim((string) $role->spatie_role_name) : null,
        ]];
    }

    private function plan(User $actor, User $subject, array $target): array
    {
        $uid = (string) $subject->getKey();
        $morph = (string) $subject->getMorphClass();
        $roleTable = $this->table('roles');
        $rolePivot = $this->table('model_has_roles');
        $direct = $this->table('model_has_permissions');
        $rolePermissions = $this->table('role_has_permissions');
        $assignments = DB::table('user_access_assignments')->where('user_id', $uid)->limit(2)
            ->get(['id', 'access_role_id', 'access_level_id', 'assigned_by_user_id']);
        $assignment = $assignments->count() === 1 ? (array) $assignments->first() : null;
        $rows = DB::table($rolePivot.' as piv')->leftJoin($roleTable.' as r', 'r.id', '=', 'piv.role_id')
            ->where('piv.model_id', $uid)->where('piv.model_type', $morph)
            ->limit(33)->get(['piv.role_id', 'r.name', 'r.guard_name']);
        $known = DB::table('access_roles')->whereNotNull('spatie_role_name')->pluck('spatie_role_name')
            ->map(static fn ($name) => trim((string) $name))->filter()->unique()->all();
        $roles = []; $foreign = []; $orphans = []; $unowned = []; $unknownForeign = [];
        foreach ($rows as $row) {
            $id = (string) $row->role_id;
            $name = (string) ($row->name ?? '');
            $guard = (string) ($row->guard_name ?? '');
            $inherited = DB::table($rolePermissions)->where('role_id', $id)
                ->pluck('permission_id')->map('strval')->sort()->values()->all();
            $mapped = in_array($name, $known, true);
            $roles[] = ['id' => $id, 'name' => $name ?: '(orphan)', 'guard' => $guard ?: '(missing)',
                'catalog_mapped' => $mapped, 'inherited_permission_count' => count($inherited),
                'inherited_permissions_sha256' => hash('sha256', json_encode($inherited, JSON_THROW_ON_ERROR))];
            if ($name === '') $orphans[] = $id;
            elseif ($guard !== 'web') {
                $foreign[] = $id;
                if (!$mapped) $unknownForeign[] = $id;
            } elseif (!$mapped) $unowned[] = $id;
        }
        sort($foreign, SORT_STRING);
        sort($orphans, SORT_STRING);
        sort($unowned, SORT_STRING);
        sort($unknownForeign, SORT_STRING);
        usort($roles, static fn ($a, $b) => strcmp($a['id'], $b['id']));
        $directIds = DB::table($direct)->where('model_id', $uid)->where('model_type', $morph)
            ->pluck('permission_id')->map('strval')->sort()->values()->all();
        $roleIds = array_map(static fn ($r) => (string) $r['id'], $roles);
        sort($roleIds, SORT_STRING);
        $canonical = $target['spatie_role'] === null ? [] : DB::table($roleTable)
            ->where('guard_name', 'web')->where('name', $target['spatie_role'])->pluck('id')->map('strval')->all();
        $targetCatalog = [];
        foreach (['access_role_menu_permissions', 'access_role_portal_permissions'] as $table) {
            $targetCatalog[$table] = DB::table($table)->where('access_role_id', $target['role_id'])
                ->where(function ($q) use ($target): void {
                    $q->whereNull('access_level_id');
                    if ($target['level_id'] !== null) $q->orWhere('access_level_id', $target['level_id']);
                })->orderBy('id')->get()->map(static fn ($row) => (array) $row)->all();
        }
        $snapshot = ['assignment' => $assignment, 'role_pivots' => $roleIds, 'direct_permissions' => $directIds];
        $blocked = $assignments->count() !== 1 || $rows->count() > 32
            || $orphans !== [] || $unowned !== [] || $unknownForeign !== []
            || ($target['spatie_role'] !== null && count($canonical) !== 1)
            || $uid === (string) $actor->getKey();
        // Protect the last ADMIN assignment even when another user tries to
        // demote it. This does not grant ADMIN privileges via Spatie roles.
        $currentRoleCode = $assignment ? strtoupper((string) DB::table('access_roles')
            ->where('id', (string) $assignment['access_role_id'])->value('code')) : '';
        if ($currentRoleCode === 'ADMIN' && $target['role_code'] !== 'ADMIN') {
            $adminRoleIds = DB::table('access_roles')->where('code', 'ADMIN')->pluck('id')->all();
            $activeAdmins = DB::table('user_access_assignments as ua')
                ->join('users as u', 'u.id', '=', 'ua.user_id')
                ->whereIn('ua.access_role_id', $adminRoleIds)
                ->where('u.is_active', true)->count();
            if ($activeAdmins <= 1) {
                $blocked = true;
            }
        }
        if (!in_array($target['role_code'], ['STAKEHOLDER', 'OBSERVER'], true)
            && trim((string) ($subject->nisj ?? '')) === '') $blocked = true;
        $status = $blocked ? 'BLOCKED'
            : ($foreign !== [] ? 'MIGRATION_REVIEW_REQUIRED' : 'READY_TO_SAVE');
        $fingerprint = hash('sha256', json_encode([
            'contract' => 'ERP-PD-FIX-V1-I18', 'uid' => $uid, 'morph' => $morph,
            'target' => $target, 'snapshot' => $snapshot, 'roles' => $roles,
            'canonical' => $canonical, 'target_catalog' => $targetCatalog,
        ], JSON_THROW_ON_ERROR));
        return compact('status', 'roles', 'foreign', 'orphans', 'unowned', 'unknownForeign',
            'snapshot') + ['plan_sha256' => $fingerprint, 'target' => $target];
    }

    private function publicPlan(array $plan): array
    {
        return [
            'contract' => 'ERP-PD-FIX-V1-I18', 'mode' => 'READ_ONLY_PREFLIGHT',
            'status' => $plan['status'],
            'target_access' => $plan['target']['role_code'].'/'.$plan['target']['level_code'],
            'role_pivots' => $plan['roles'],
            'foreign_guard_role_ids_to_review' => $plan['foreign'],
            'unowned_web_role_ids_blocking' => $plan['unowned'],
            'orphan_role_ids_blocking' => $plan['orphans'],
            'unknown_foreign_role_ids_blocking' => $plan['unknownForeign'],
            'plan_sha256' => $plan['plan_sha256'],
            'can_save_normally' => $plan['status'] === 'READY_TO_SAVE',
            'can_guarded_migrate' => $plan['status'] === 'MIGRATION_REVIEW_REQUIRED',
            'next_step' => match ($plan['status']) {
                'READY_TO_SAVE' => 'Tidak ada legacy role blocker. Gunakan Save Access standar.',
                'MIGRATION_REVIEW_REQUIRED' => 'Tinjau seluruh role legacy dan risiko privilege loss, lalu ketik MIGRATE untuk migrasi dan Save atomik.',
                default => 'Ada role orphan/unowned, actor self, NISJ/Matrix/ADMIN safety, atau katalog guard tidak sesuai. Review manual; tidak ada write.',
            },
            'database_writes' => 0,
        ];
    }

    private function table(string $key): string
    {
        $name = (string) config('permission.table_names.'.$key, $key);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) throw new RuntimeException('Unsafe Spatie table: '.$key);
        return $name;
    }

    private function writePrivateBackup(array $data): string
    {
        $dir = storage_path('app/private/erp-pd-fix/i18');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Private backup directory tidak dapat dibuat; tidak ada DB writes.');
        }
        if (is_link($dir)) throw new RuntimeException('Symlink backup directory ditolak.');
        $name = 'i18-'.bin2hex(random_bytes(16)).'.json';
        $file = $dir.DIRECTORY_SEPARATOR.$name;
        $oldUmask = umask(0077);
        try { $handle = fopen($file, 'x'); } finally { umask($oldUmask); }
        if ($handle === false) throw new RuntimeException('Private backup create gagal.');
        try {
            chmod($file, 0600);
            $body = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (fwrite($handle, $body) !== strlen($body) || !fflush($handle)) {
                throw new RuntimeException('Private backup write tidak lengkap; no DB writes.');
            }
        } finally { fclose($handle); }
        return $name;
    }
}
