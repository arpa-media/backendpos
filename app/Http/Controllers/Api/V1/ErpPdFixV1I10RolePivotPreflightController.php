<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * ERP-PD-FIX-V1-I10. READ-ONLY preflight for User Management role editor.
 * Route requires the existing user_management.view + .edit Matrix gates.
 * No cross-guard pivot is ever deleted through HTTP.
 */
final class ErpPdFixV1I10RolePivotPreflightController extends Controller
{
    public function __invoke(Request $request, string $userId)
    {
        $input = $request->validate([
            'access_role_id' => ['required', 'string'],
            'access_level_id' => ['required', 'string'],
        ]);
        $user = User::query()->findOrFail($userId);
        if ((bool) config('permission.teams', false)
            || !array_key_exists('web', (array) config('auth.guards', []))) {
            throw new RuntimeException('Matrix preflight requires configured Spatie web guard and teams=false.');
        }
        $role = DB::table('access_roles')->where('id', $input['access_role_id'])
            ->first(['id', 'code', 'is_active', 'spatie_role_name']);
        $level = DB::table('access_levels')->where('id', $input['access_level_id'])
            ->first(['id', 'code', 'is_active']);
        $roleCode = strtoupper(trim((string) ($role->code ?? '')));
        $levelCode = strtoupper(trim((string) ($level->code ?? '')));
        if (!$role || !$level || !(bool) $role->is_active || !(bool) $level->is_active
            || $roleCode !== 'FINANCE' || !in_array($levelCode, ['REVIEWER', 'APPROVER'], true)) {
            throw ValidationException::withMessages([
                'access_role_id' => ['Preflight hanya mendukung FINANCE/REVIEWER atau FINANCE/APPROVER yang aktif.'],
            ]);
        }

        $roleTable = $this->tableName('roles');
        $pivotTable = $this->tableName('model_has_roles');
        $rolePermissionTable = $this->tableName('role_has_permissions');
        foreach ([$roleTable, $pivotTable, $rolePermissionTable, 'user_access_assignments'] as $name) {
            if (!Schema::hasTable($name)) throw new RuntimeException('Required role preflight table missing: '.$name);
        }
        $assignments = DB::table('user_access_assignments')->where('user_id', (string) $user->getKey())
            ->limit(2)->get(['access_role_id', 'access_level_id']);
        $known = DB::table('access_roles')->whereNotNull('spatie_role_name')
            ->pluck('spatie_role_name')->map(static fn ($value) => trim((string) $value))
            ->filter()->unique()->all();
        $rows = DB::table($pivotTable.' as pivot')
            ->leftJoin($roleTable.' as role', 'role.id', '=', 'pivot.role_id')
            ->where('pivot.model_type', (string) $user->getMorphClass())
            ->where('pivot.model_id', (string) $user->getKey())
            ->limit(33)->get(['pivot.role_id', 'role.name', 'role.guard_name']);

        $roles = [];
        $foreign = [];
        $unowned = [];
        $orphans = [];
        foreach ($rows->take(32) as $row) {
            $id = (string) $row->role_id;
            $guard = (string) ($row->guard_name ?? '');
            $name = (string) ($row->name ?? '');
            $orphan = $name === '';
            $count = $orphan ? 0 : DB::table($rolePermissionTable)->where('role_id', $id)->count();
            $roles[] = ['id' => $id, 'name' => $orphan ? '(orphan)' : $name,
                'guard' => $guard ?: '(missing)', 'inherited_permission_count' => $count];
            if ($orphan) $orphans[] = $id;
            elseif ($guard !== 'web') $foreign[] = $id;
            elseif (!in_array($name, $known, true)) $unowned[] = $id;
        }
        sort($foreign, SORT_STRING);
        sort($orphans, SORT_STRING);
        sort($unowned, SORT_STRING);
        $blocked = $assignments->count() !== 1 || $rows->count() > 32 || $orphans !== [] || $unowned !== [];

        $spatieName = trim((string) ($role->spatie_role_name ?? ''));
        if ($spatieName !== '') {
            $web = DB::table($roleTable)->where('name', $spatieName)
                ->where('guard_name', 'web')->limit(2)->get(['id']);
            if ($web->count() !== 1) $blocked = true;
        }
        $status = $blocked ? 'BLOCKED' : ($foreign !== [] ? 'MIGRATION_REVIEW_REQUIRED' : 'NO_CROSS_GUARD_BLOCKER');
        $current = $assignments->count() === 1 ? $assignments->first() : null;
        $currentRole = $current ? DB::table('access_roles')->where('id', $current->access_role_id)->value('code') : null;
        $currentLevel = $current && $current->access_level_id
            ? DB::table('access_levels')->where('id', $current->access_level_id)->value('code') : null;

        return ApiResponse::ok([
            'contract' => 'ERP-PD-FIX-V1-I10',
            'mode' => 'READ_ONLY_PREFLIGHT',
            'status' => $status,
            'current_access' => strtoupper(trim((string) $currentRole)).'/'.strtoupper(trim((string) ($currentLevel ?? 'NONE'))),
            'target_access' => $roleCode.'/'.$levelCode,
            'role_pivots' => $roles,
            'foreign_guard_role_ids_to_review' => $foreign,
            'unowned_web_role_ids_blocking' => $unowned,
            'orphan_role_ids_blocking' => $orphans,
            'can_attempt_save' => $status === 'NO_CROSS_GUARD_BLOCKER',
            'next_step' => $status === 'MIGRATION_REVIEW_REQUIRED'
                ? 'Jalankan CLI I09 READ-ONLY, tinjau privilege loss, lalu migrasi eksplisit. Tidak ada HTTP auto-detach.'
                : ($status === 'BLOCKED' ? 'Audit orphan/unowned role dan assignment sebelum menyimpan.'
                    : 'Preflight lolos. Simpan melalui User Management; backend masih melakukan validasi atomik.'),
            'database_writes' => 0,
        ], 'Role reassignment preflight — read only');
    }

    private function tableName(string $key): string
    {
        $name = (string) config('permission.table_names.'.$key, $key);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) {
            throw new RuntimeException('Unsafe Spatie table name: '.$key);
        }
        return $name;
    }
}
