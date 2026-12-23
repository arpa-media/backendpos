<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Domain\PurchasingV2\ErpV8I03Hf06ApprovalPermissionNormalizer;
use App\Domain\Security\ErpPermissionV1I05PivotDelta;
use App\Models\AccessRole;
use App\Models\User;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Explicit Access Matrix writer only (never called by session hydration).
 * Auth and Fund Request decision gates are untouched. Reconciles ONLY direct
 * permissions owned by the menu/Matrix catalog, not arbitrary other pivot IDs.
 * Role pivots are never changed by menu/portal edits; explicit reassignment
 * may update canonical web role IDs after cross-guard safety checks.
 */
final class ErpPermissionV1I05MatrixReconciler
{
    private const APPROVAL_PREFIX = 'purchasing_v2.approval.chamber.';

    /**
     * @param list<string> $userIds
     * @param list<string> $desiredNames
     * @return array{users:int,changed:int,permissions_added:int,permissions_removed:int,roles_added:int,roles_removed:int}
     */
    public function reconcile(
        array $userIds,
        string $accessRoleId,
        ?string $accessLevelId,
        array $desiredNames,
        bool $reassignRole = false,
    ): array {
        // ERP-FIX-V1-I09: Sanctum/session authentication guard is NOT the
        // Spatie permission namespace. Matrix-owned permissions are canonical
        // on `web` even when AUTH_GUARD is customized by a deployment.
        // Teams needs an explicit team-aware migration and must not be guessed.
        if ((bool) config('permission.teams', false)) {
            throw new RuntimeException('I09: Spatie teams=true is unsupported by the current Matrix pivot schema; no writes. Review config/permission.php and clear config cache only after confirming teams is not used.');
        }
        if (! array_key_exists('web', (array) config('auth.guards', []))) {
            throw new RuntimeException('I09: canonical Spatie web guard is not configured; no writes.');
        }
        $ids = array_values(array_unique(array_filter(array_map('strval', $userIds), static fn ($s) => $s !== '')));
        sort($ids, SORT_STRING);
        $stats = ['users' => count($ids), 'changed' => 0, 'permissions_added' => 0,
            'permissions_removed' => 0, 'roles_added' => 0, 'roles_removed' => 0];
        if ($ids === []) return $stats;
        if ($accessRoleId === '') throw new RuntimeException('Access Role ID required.');

        $role = AccessRole::query()->with('userType')->find($accessRoleId);
        if (!$role || !(bool) $role->is_active) throw new RuntimeException('Inactive or missing Access Role.');
        $roleCode = strtoupper(trim((string) $role->code));
        $levelCode = $accessLevelId === null ? '' : (string) DB::table('access_levels')->where('id', $accessLevelId)->value('code');
        if ($accessLevelId !== null && $levelCode === '') throw new RuntimeException('Access Level does not exist.');

        $desiredNames = array_values(array_unique(array_filter(array_map('strval', $desiredNames), static fn ($n) => trim($n) !== '')));
        sort($desiredNames, SORT_STRING);
        $this->assertApprovalContract($roleCode, $levelCode, $desiredNames);

        $permTable = (string) config('permission.table_names.permissions', 'permissions');
        $pivot = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $rolePivot = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $rolePermissionPivot = (string) config('permission.table_names.role_has_permissions', 'role_has_permissions');
        $rolesTable = (string) config('permission.table_names.roles', 'roles');
        foreach ([$permTable, $pivot, $rolesTable, $rolePivot, $rolePermissionPivot,
            'access_menus', 'user_access_assignments'] as $name) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/D', $name) || !Schema::hasTable($name)) {
                throw new RuntimeException('Missing/unsafe required table: '.$name);
            }
        }
        $ownedNames = $this->ownedNames();
        $unownedDesired = array_values(array_diff($desiredNames, $ownedNames));
        if ($unownedDesired !== []) {
            throw new RuntimeException('Desired permission is not defined by an owned Access Matrix menu or canonical bridge: '
                . implode(', ', $unownedDesired));
        }
        $permissionRows = DB::table($permTable)->where('guard_name', 'web')->whereIn('name', $ownedNames)
            ->get(['id', 'name']);
        $nameToId = [];
        foreach ($permissionRows as $row) {
            if (array_key_exists((string) $row->name, $nameToId)) {
                throw new RuntimeException('Duplicate permission name for web guard: '.$row->name);
            }
            $nameToId[(string) $row->name] = (string) $row->id;
        }
        $missing = array_values(array_diff($desiredNames, array_keys($nameToId)));
        if ($missing !== []) throw new RuntimeException('I05 missing web permission catalog: '.implode(', ', $missing));
        $ownedPermissionIds = array_values($nameToId);
        $desiredPermissionIds = array_map(static fn ($name) => $nameToId[$name], $desiredNames);

        // Role ownership is the set of Access Matrix role mappings, NOT every
        // Spatie role in the system. Preserve unrelated roles and foreign guards.
        $knownRoleNames = DB::table('access_roles')->whereNotNull('spatie_role_name')
            ->pluck('spatie_role_name')->map(static fn ($x): string => trim((string) $x))
            ->filter()->unique()->values()->all();
        $webRoleIds = DB::table($rolesTable)->where('guard_name', 'web')
            ->whereIn('name', $knownRoleNames)->pluck('id')->map('strval')->all();
        $desiredRoleId = null;
        if ($role->spatie_role_name) {
            $matches = DB::table($rolesTable)->where('guard_name', 'web')
                ->where('name', (string) $role->spatie_role_name)->limit(2)->get(['id']);
            if ($matches->count() !== 1) throw new RuntimeException('Canonical web Spatie role missing/duplicate.');
            $desiredRoleId = (string) $matches->first()->id;
        }
        $modelType = (new User())->getMorphClass();

        return DB::transaction(function () use ($ids, $accessRoleId, $accessLevelId, $role,
            $stats, $pivot, $rolePivot, $rolePermissionPivot, $permTable, $rolesTable, $modelType, $ownedPermissionIds,
            $desiredPermissionIds, $webRoleIds, $desiredRoleId, $knownRoleNames, $reassignRole) {
            foreach (array_chunk($ids, 100) as $chunk) {
                // Lock each user row before checking assignments and both pivots.
                // Other project writers should observe the same user-level lock.
                $locked = User::query()->whereIn('id', $chunk)->orderBy('id')->lockForUpdate()->get(['id']);
                if ($locked->count() !== count($chunk)) throw new RuntimeException('User missing during Matrix synchronization.');
                $assignments = DB::table('user_access_assignments')->whereIn('user_id', $chunk)
                    ->lockForUpdate()->get(['user_id', 'access_role_id', 'access_level_id'])->keyBy('user_id');
                // ERP-PERMISSION-V1-I06: one bounded pivot SELECT per 100-user
                // chunk, rather than one SELECT per user. User/assignment locks
                // are already held; no permission decision or write is changed.
                $existingByUser = [];
                $existingRows = DB::table($pivot)->whereIn('model_id', $chunk)
                    ->where('model_type', $modelType)->get(['model_id', 'permission_id']);
                foreach ($existingRows as $existing) {
                    $existingByUser[(string) $existing->model_id][] = (string) $existing->permission_id;
                }
                foreach ($chunk as $userId) {
                    $a = $assignments->get($userId);
                    if (!$a || (string) $a->access_role_id !== (string) $accessRoleId
                        || (string) ($a->access_level_id ?? '') !== (string) ($accessLevelId ?? '')) {
                        throw new RuntimeException('Concurrent Access Assignment drift detected. Transaction rolled back.');
                    }
                    $before = $existingByUser[$userId] ?? [];
                    $delta = ErpPermissionV1I05PivotDelta::calculate($before, $desiredPermissionIds, $ownedPermissionIds);

                    $roleDelta = ['insert' => [], 'delete' => []];
                    $userDesiredRoleId = $desiredRoleId;
                    if ($reassignRole) {
                        $existingRoles = DB::table($rolePivot)
                            ->join($rolesTable, $rolesTable.'.id', '=', $rolePivot.'.role_id')
                            ->where($rolePivot.'.model_id', $userId)->where($rolePivot.'.model_type', $modelType)
                            ->get([$rolesTable.'.id', $rolesTable.'.name', $rolesTable.'.guard_name']);
                        foreach ($existingRoles as $r) {
                            if ((string) $r->guard_name !== 'web') {
                                if ((string) $r->name !== (string) ($role->spatie_role_name ?? '')
                                    || !in_array((string) $r->name, $knownRoleNames, true)) {
                                    throw new RuntimeException('Unknown/cross-guard legacy role conflicts with reassignment; guarded migration required.');
                                }
                                // Do not silently add the web equivalent: it could inherit
                                // additional role_has_permissions outside the Matrix.
                                $userDesiredRoleId = null;
                            } elseif (!in_array((string) $r->id, $webRoleIds, true)) {
                                throw new RuntimeException('Unowned web role present on reassignment; audit before changing access role.');
                            }
                        }
                        $allCurrentIds = $existingRoles->pluck('id')->map('strval')->all();
                        $roleDelta = ErpPermissionV1I05PivotDelta::calculate($allCurrentIds,
                            $userDesiredRoleId === null ? [] : [$userDesiredRoleId], $webRoleIds);
                    }
                    if ($delta['delete'] !== []) DB::table($pivot)->where('model_id', $userId)
                        ->where('model_type', $modelType)->whereIn('permission_id', $delta['delete'])->delete();
                    if ($delta['insert'] !== []) DB::table($pivot)->insertOrIgnore(array_map(static fn ($id) => [
                        'permission_id' => $id, 'model_type' => $modelType, 'model_id' => $userId,
                    ], $delta['insert']));
                    if ($roleDelta['delete'] !== []) DB::table($rolePivot)->where('model_id', $userId)
                        ->where('model_type', $modelType)->whereIn('role_id', $roleDelta['delete'])->delete();
                    if ($roleDelta['insert'] !== []) DB::table($rolePivot)->insertOrIgnore(array_map(static fn ($id) => [
                        'role_id' => $id, 'model_type' => $modelType, 'model_id' => $userId,
                    ], $roleDelta['insert']));
                    $stats['permissions_added'] += count($delta['insert']);
                    $stats['permissions_removed'] += count($delta['delete']);
                    $stats['roles_added'] += count($roleDelta['insert']);
                    $stats['roles_removed'] += count($roleDelta['delete']);
                    if ($delta['insert'] !== [] || $delta['delete'] !== [] ||
                        $roleDelta['insert'] !== [] || $roleDelta['delete'] !== []) $stats['changed']++;
                }

                // ERP-PD-FIX-V1-I08: a successful Matrix save MUST mean the
                // direct Spatie pivot is exactly the desired Matrix-owned set.
                // Re-read within the same transaction (under the user locks)
                // so an incomplete write cannot be reported as successful.
                $actualByUser = [];
                $postRows = DB::table($pivot)->whereIn('model_id', $chunk)
                    ->where('model_type', $modelType)
                    ->whereIn('permission_id', $ownedPermissionIds)
                    ->get(['model_id', 'permission_id']);
                foreach ($postRows as $row) {
                    $actualByUser[(string) $row->model_id][(string) $row->permission_id] = true;
                }
                $expected = array_fill_keys(array_map('strval', $desiredPermissionIds), true);
                foreach ($chunk as $userId) {
                    $actual = $actualByUser[(string) $userId] ?? [];
                    $missing = array_diff_key($expected, $actual);
                    $unexpected = array_diff_key($actual, $expected);
                    if ($missing !== [] || $unexpected !== []) {
                        throw new RuntimeException('I08 Matrix/Spatie postwrite mismatch; transaction rolled back '
                            .'(user_sha256='.substr(hash('sha256', (string) $userId), 0, 16)
                            .', missing='.count($missing).', unexpected='.count($unexpected).').');
                    }
                }

                // Do not silently claim that Matrix denies a permission when
                // a legacy WEB role still inherits it. Never revoke an unknown
                // role here: stop and require guarded role-pivot review.
                $unexpectedInherited = DB::table($rolePivot.' as mr')
                    ->join($rolePermissionPivot.' as rp', 'rp.role_id', '=', 'mr.role_id')
                    ->join($permTable.' as p', 'p.id', '=', 'rp.permission_id')
                    ->where('mr.model_type', $modelType)
                    ->whereIn('mr.model_id', $chunk)
                    ->where('p.guard_name', 'web')
                    ->whereIn('rp.permission_id', $ownedPermissionIds)
                    ->whereNotIn('rp.permission_id', $desiredPermissionIds)
                    ->exists();
                if ($unexpectedInherited) {
                    throw new RuntimeException('I08 Matrix/Spatie inherited WEB permission conflict; '
                        .'transaction rolled back. Run php artisan erp:fix-bug:i01-matrix-parity for role inventory; review selected role dry-run before explicit normalization.');
                }
            }
            // No document/status/task writes. Authorization of approval actions
            // remains in FundRequestV2V7I05ChamberApprovalGate and Matrix service.
            return $stats;
        }, 3);
    }

    /** All menu permission names, including inactive menus, so OFF is revocable. */
    public function ownedNames(): array
    {
        $names = ['auth.me', 'owner_overview.sale_detail.view'];
        foreach (DB::table('access_menus')->get([
            'permission_view', 'permission_create', 'permission_update', 'permission_delete',
        ]) as $menu) {
            foreach (['permission_view', 'permission_create', 'permission_update', 'permission_delete'] as $column) {
                $value = trim((string) ($menu->$column ?? ''));
                if ($value !== '') $names[] = $value;
            }
        }
        foreach (FundRequestV2V7I02MatrixCatalog::chamberEntitlements() as $item) {
            $names[] = (string) $item['approval_view'];
            $names[] = (string) $item['approval_process'];
        }
        return array_values(array_unique($names));
    }

    /** Strict per-chamber approval View/Process invariant: no cross-level grants. */
    public function assertApprovalContract(string $role, string $level, array $desired): void
    {
        $canonical = [];
        foreach (FundRequestV2V7I02MatrixCatalog::chamberEntitlements() as $chamber => $item) {
            $canonical[$item['approval_view']] = [$chamber, 'view'];
            $canonical[$item['approval_process']] = [$chamber, 'process'];
        }
        $seen = array_fill_keys($desired, true);
        foreach ($desired as $name) {
            if (!str_starts_with($name, self::APPROVAL_PREFIX)) continue;
            if (!isset($canonical[$name])) throw new RuntimeException('Non-canonical PRv2 approval grant refused: '.$name);
            [$chamber, $mode] = $canonical[$name];
            if ($role !== 'ADMIN' || $level !== 'DEFAULT') {
                if ($role !== 'EXECUTIVE' || !\App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy::isExecutiveLevelForChamber($level, $chamber)) {
                    throw new RuntimeException('Cross-role/level PRv2 approval grant refused.');
                }
            }
            if ($mode === 'process' && !isset($seen[FundRequestV2V7I02MatrixCatalog::chamberEntitlements()[$chamber]['approval_view']])) {
                throw new RuntimeException('PRv2 Process grant requires matching View grant.');
            }
        }
        $normal = ErpV8I03Hf06ApprovalPermissionNormalizer::reconcile($desired,
            $desired, $role, $level);
        if (array_diff($desired, $normal) !== []) throw new RuntimeException('Approval normalizer rejected requested grant.');
    }
}
