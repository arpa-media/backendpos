<?php

namespace App\Services;

use App\Models\AccessLevel;
use App\Models\AccessMenu;
use App\Models\AccessPortal;
use App\Models\AccessRole;
use App\Models\AccessRoleMenuPermission;
use App\Models\AccessRolePortalPermission;
use App\Models\AccessUserType;
use App\Models\Assignment;
use App\Models\Employee;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserReportOutletAssignment;
use App\Models\UserAccessAssignment;
use App\Support\UserManagementCatalog;
use App\Services\Security\ErpFixBugV1I01Hf02MatrixWriter;
use App\Support\ErpFixV1I10LegacyMatrixCatalog;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;

class UserManagementService
{
    public function __construct(
        private readonly ReportPortalAccessService $reportPortalAccess,
        private readonly HrSquadUserWiringService $hrSquadWiring,
    ) {
    }

    public function ensureAccessAssignment(User $user): UserAccessAssignment
    {
        $existing = UserAccessAssignment::query()
            ->with(['role.userType', 'level'])
            ->firstWhere('user_id', $user->id);

        if ($existing) {
            return $existing;
        }

        $user->loadMissing('roles');
        $roleNames = $user->roles->pluck('name')->map(fn ($name) => strtolower((string) $name))->all();

        $defaultRole = AccessRole::query()->with('userType')
            ->where('code', 'SQUAD_DEFAULT')
            ->orWhere('code', 'CASHIER')
            ->first();

        $targetCode = 'SQUAD_DEFAULT';
        foreach (['admin' => 'ADMIN', 'manager' => 'MANAGER', 'warehouse' => 'WAREHOUSE', 'cashier' => 'CASHIER', 'stakeholder' => 'STAKEHOLDER', 'observer' => 'OBSERVER'] as $spatie => $code) {
            if (in_array($spatie, $roleNames, true)) {
                $targetCode = $code;
                break;
            }
        }

        $accessRole = AccessRole::query()->with('userType')->firstWhere('code', $targetCode)
            ?? $defaultRole
            ?? AccessRole::query()->with('userType')->first();

        $defaultLevel = AccessLevel::query()->where('code', 'DEFAULT')->first()
            ?? AccessLevel::query()->first();

        $assignment = UserAccessAssignment::query()->create([
            'user_id' => $user->id,
            'access_role_id' => $accessRole?->id,
            'access_level_id' => $defaultLevel?->id,
            'assigned_by_user_id' => null,
        ]);

        return $assignment->load(['role.userType', 'level']);
    }

    public function buildSessionAccess(User $user, ?UserAccessAssignment $knownAssignment = null, bool $readOnly = false): array
    {
        // ERP-FIX-V1-I02: resolving Access Matrix visibility may not repair
        // Console catalog/permissions as a hidden side effect. Catalog recovery
        // is a separate explicit maintenance workflow, not an access read.
        $assignment = $knownAssignment ?? ($readOnly
            ? UserAccessAssignment::query()->with(['role.userType', 'level'])->firstWhere('user_id', $user->getKey())
            : $this->ensureAccessAssignment($user));
        if ($assignment === null) {
            // Fail closed: an absent Matrix assignment grants no portal/menu.
            return ['role' => null, 'user_type' => null, 'level' => null, 'portals' => [], 'menus' => []];
        }
        $roleId = $assignment->access_role_id;
        $levelId = $assignment->access_level_id;

        $portals = AccessPortal::query()->where('is_active', true)->orderBy('sort_order')->get();
        $menus = AccessMenu::query()->with('portal')->where('is_active', true)->orderBy('sort_order')->get();

        $basePortalRows = AccessRolePortalPermission::query()
            ->where('access_role_id', $roleId)
            ->whereNull('access_level_id')
            ->get()
            ->keyBy('portal_id');

        $exactPortalRows = $levelId
            ? AccessRolePortalPermission::query()->where('access_role_id', $roleId)->where('access_level_id', $levelId)->get()->keyBy('portal_id')
            : collect();

        $baseMenuRows = AccessRoleMenuPermission::query()
            ->where('access_role_id', $roleId)
            ->whereNull('access_level_id')
            ->get()
            ->keyBy('menu_id');

        $exactMenuRows = $levelId
            ? AccessRoleMenuPermission::query()->where('access_role_id', $roleId)->where('access_level_id', $levelId)->get()->keyBy('menu_id')
            : collect();

        $menuPermissionMap = $menus->mapWithKeys(function (AccessMenu $menu) use ($baseMenuRows, $exactMenuRows) {
            $effective = $exactMenuRows->get($menu->id) ?: $baseMenuRows->get($menu->id);

            return [
                (string) $menu->id => [
                    'can_view' => (bool) ($effective->can_view ?? false),
                    'can_create' => (bool) ($effective->can_create ?? false),
                    'can_edit' => (bool) ($effective->can_edit ?? false),
                    'can_delete' => (bool) ($effective->can_delete ?? false),
                ],
            ];
        });

        $portalSnapshots = $portals->map(function (AccessPortal $portal) use ($basePortalRows, $exactPortalRows, $menus, $menuPermissionMap) {
            $effective = $exactPortalRows->get($portal->id) ?: $basePortalRows->get($portal->id);
            $portalCode = strtolower((string) $portal->code);
            $hasVisibleChildMenu = $this->portalAllowsImplicitVisibility($portalCode)
                && $menus->where('portal_id', $portal->id)->contains(function (AccessMenu $menu) use ($menuPermissionMap) {
                    return (bool) ($menuPermissionMap->get((string) $menu->id)['can_view'] ?? false);
                });

            return [
                'id' => (string) $portal->id,
                'code' => (string) $portal->code,
                'name' => (string) $portal->name,
                'can_view' => (bool) ($effective->can_view ?? false) || $hasVisibleChildMenu,
            ];
        })->values()->all();

        $visiblePortalCodes = collect($portalSnapshots)
            ->filter(fn ($row) => !empty($row['can_view']))
            ->map(fn ($row) => strtolower((string) $row['code']))
            ->values()
            ->all();

        $menuSnapshots = $menus->map(function (AccessMenu $menu) use ($menuPermissionMap, $visiblePortalCodes) {
            $effective = $menuPermissionMap->get((string) $menu->id, [
                'can_view' => false,
                'can_create' => false,
                'can_edit' => false,
                'can_delete' => false,
            ]);
            $portalCode = strtolower((string) ($menu->portal?->code ?? ''));
            $portalVisible = in_array($portalCode, $visiblePortalCodes, true);
            $standaloneHiddenAccess = $this->menuAllowsHiddenPortalAccess($menu);
            // I02: landing routes are not exempt from explicit Matrix menu View.
            // An available portal must never manufacture a missing menu grant.
            $isLegacyPolicy = ErpFixV1I10LegacyMatrixCatalog::isPolicyPath((string) $menu->path);
            $canView = ! $isLegacyPolicy && ($portalVisible || $standaloneHiddenAccess)
                && (bool) ($effective['can_view'] ?? false);

            return [
                'id' => (string) $menu->id,
                'code' => (string) $menu->code,
                'name' => (string) $menu->name,
                'path' => (string) $menu->path,
                'portal_id' => $menu->portal_id ? (string) $menu->portal_id : null,
                'portal_code' => $portalCode,
                'portal_name' => (string) ($menu->portal?->name ?? ''),
                'can_view' => $canView,
                'can_create' => ! $isLegacyPolicy && $portalVisible && (bool) ($effective['can_create'] ?? false),
                'can_edit' => $portalVisible && (bool) ($effective['can_edit'] ?? false),
                'can_delete' => ! $isLegacyPolicy && $portalVisible && (bool) ($effective['can_delete'] ?? false),
                // STOCK-HPP-ITERASI-01: keep permission metadata inside the
                // session snapshot so PermissionOrSnapshot and the frontend
                // can honor Access Matrix changes immediately, even before a
                // user's direct Spatie permissions are re-synchronized.
                'permission_view' => $menu->permission_view ? (string) $menu->permission_view : null,
                'permission_create' => $menu->permission_create ? (string) $menu->permission_create : null,
                'permission_update' => $menu->permission_update ? (string) $menu->permission_update : null,
                'permission_delete' => $menu->permission_delete ? (string) $menu->permission_delete : null,
            ];
        })->values()->all();

        // ERP-FIX-V1-I02: do not synthesize Owner Overview View for ADMIN.
        // The existing Access Matrix owner-overview-detail-sales row decides.
        $menuSnapshots = $this->prioritizePosDashboardMenu($menuSnapshots, $assignment);

        return [
            'role' => $assignment->role ? [
                'id' => (string) $assignment->role->id,
                'code' => (string) $assignment->role->code,
                'name' => (string) $assignment->role->name,
                'spatie_role_name' => $assignment->role->spatie_role_name,
            ] : null,
            'user_type' => $assignment->role?->userType ? [
                'id' => (string) $assignment->role->userType->id,
                'code' => (string) $assignment->role->userType->code,
                'name' => (string) $assignment->role->userType->name,
            ] : null,
            'level' => $assignment->level ? [
                'id' => (string) $assignment->level->id,
                'code' => (string) $assignment->level->code,
                'name' => (string) $assignment->level->name,
            ] : null,
            'portals' => $portalSnapshots,
            'menus' => $menuSnapshots,
        ];
    }

    protected function prioritizePosDashboardMenu(array $menuSnapshots, UserAccessAssignment $assignment): array
    {
        $roleCode = strtoupper((string) ($assignment->role?->code ?? ''));
        $userTypeCode = strtoupper((string) ($assignment->role?->userType?->code ?? ''));

        if ($roleCode !== 'CASHIER' && $userTypeCode !== 'POS') {
            return $menuSnapshots;
        }

        $dashboardIndex = null;
        foreach ($menuSnapshots as $index => $menu) {
            if ((string) ($menu['path'] ?? '') === '/c/dashboard') {
                $dashboardIndex = $index;
                break;
            }
        }

        if ($dashboardIndex === null || $dashboardIndex === 0) {
            return $menuSnapshots;
        }

        $dashboardMenu = $menuSnapshots[$dashboardIndex];
        unset($menuSnapshots[$dashboardIndex]);

        return array_values(array_merge([$dashboardMenu], $menuSnapshots));
    }

    private function portalAllowsImplicitVisibility(string $portalCode): bool
    {
        return in_array(strtolower($portalCode), ['finance', 'pos', 'attendance'], true);
    }

    private function menuAllowsHiddenPortalAccess(AccessMenu $menu): bool
    {
        $code = strtolower((string) $menu->code);
        $path = (string) $menu->path;

        return in_array($code, ['owner-overview-detail-sales'], true)
            || $path === '/owner-overview/detail-sales';
    }

    public function syncUserPermissions(User $user, bool $forgetPermissionCache = true): array
    {
        return DB::transaction(function () use ($user, $forgetPermissionCache) {
            ErpFixBugV1I01Hf02MatrixWriter::lockMatrixWrites();
            $assignment = $this->ensureAccessAssignment($user);
            $access = $this->buildSessionAccess($user, $assignment);
            // HOTFIX I11.01: the access snapshot already carries permission metadata.
            // Do not execute AccessMenu::find() once per visible menu (N+1) and do not
            // rebuild the same Access Matrix a second time after pivot synchronization.
            $permissionNames = $this->permissionNamesFromAccessSnapshot($access, $assignment);
            // HF02: the Matrix is the desired authority on explicit save. The writer
            // repairs missing declared WEB catalog permissions, automatically detaches
            // legacy inherited grants and verifies exact direct + role parity.
            // AuthController Backoffice login and GET /auth/me remain read-only.
            $delta = app(\App\Services\Security\ErpFixBugV1I01Hf02MatrixWriter::class)
                ->reconcile([(string) $user->getKey()], (string) $assignment->access_role_id,
                    $assignment->access_level_id ? (string) $assignment->access_level_id : null,
                    $permissionNames->all(), true);
            $changed = $delta['changed'] > 0;
            $availablePermissions = $permissionNames->all(); // verified canonical WEB set after save

            if ($changed) {
                $user->unsetRelation('roles');
                $user->unsetRelation('permissions');
                // All canonical chamber View/Process permissions were already
                // reconciled atomically above. No post-sync approval re-grants.
                if ($forgetPermissionCache) {
                    app(PermissionRegistrar::class)->forgetCachedPermissions();
                }
            }

            return [
                'assignment' => $assignment->fresh(['role.userType', 'level']),
                'access' => $access,
                'permissions' => $availablePermissions,
            ];
        }, 3);
    }

    private function permissionNamesFromAccessSnapshot(array $access, ?UserAccessAssignment $assignment = null): \Illuminate\Support\Collection
    {
        // auth.me is a technical session capability, not a business grant.
        // Every business permission below comes from the effective Matrix.
        $permissionNames = collect(['auth.me']);
        // The Executive chamber normalizer verifies exact role/level and the
        // same Matrix approval menus. This is a DENY filter, never a grant.
        $matrixExecutiveApprovals = $assignment === null ? [] :
            app(\App\Services\PurchasingV2\ErpV8I03Hf04ExecutivePermissionMatrix::class)
                ->desiredForAssignment($assignment);

        foreach (($access['menus'] ?? []) as $menu) {
            if (($menu['can_view'] ?? false) && ! empty($menu['permission_view'])) {
                $permissionNames->push((string) $menu['permission_view']);
            }
            if (($menu['can_create'] ?? false) && ! empty($menu['permission_create'])) {
                $permissionNames->push((string) $menu['permission_create']);
            }
            if (($menu['can_edit'] ?? false) && ! empty($menu['permission_update'])) {
                $permissionNames->push((string) $menu['permission_update']);
            }
            if (($menu['can_delete'] ?? false) && ! empty($menu['permission_delete'])) {
                $permissionNames->push((string) $menu['permission_delete']);
            }
        }

        // Normalize approval permissions only; never invent them from a role
        // string or from the previous Spatie pivot state.
        if ($assignment !== null) $assignment->loadMissing(['role', 'level']);
        $hf06Role = (string) ($assignment?->role?->code ?? '');
        $hf06Level = (string) ($assignment?->level?->code ?? '');
        return collect(\App\Domain\PurchasingV2\ErpV8I03Hf06ApprovalPermissionNormalizer::reconcile(
            $permissionNames->filter()->map(fn ($name) => (string) $name)->unique()->values()->all(),
            $matrixExecutiveApprovals,
            $hf06Role,
            $hf06Level
        ));
    }

    /**
     * ERP-FIX-V1-I02: one read-only projection for Matrix/Spatie drift audits.
     * No assignment, role, catalog, token, or permission is ever created here.
     * Explicit User Management mutations still own pivot reconciliation.
     *
     * @return list<string>
     */
    public function matrixPermissionNamesForUser(User $user): array
    {
        $assignment = UserAccessAssignment::query()
            ->with(['role.userType', 'level'])
            ->firstWhere('user_id', $user->getKey());
        if ($assignment === null) return [];

        $access = $this->buildSessionAccess($user, $assignment, true);
        return $this->permissionNamesFromAccessSnapshot($access, $assignment)
            ->filter()->unique()->sort()->values()->all();
    }

    public function updateUserAssignment(User $actor, User $subject, string $accessRoleId, ?string $accessLevelId, bool $hrSquadProvision = false): array
    {
        // HF02: keep assignment change and automatic Matrix projection atomic.
        // Legacy WEB/Sanctum role membership is not an edit blocker.
        $sync = DB::transaction(function () use ($subject, $accessRoleId, $accessLevelId, $actor, $hrSquadProvision) {
            ErpFixBugV1I01Hf02MatrixWriter::lockMatrixWrites();
            // ERP UPDATE V4 I05: delegate only the creation of a NEW Squad login.
            // Never extend this exception to edit/bulk role assignment of existing users.
            if ($hrSquadProvision) {
                if (! $subject->wasRecentlyCreated) {
                    throw ValidationException::withMessages(['access_role_id' => ['Delegasi HR hanya berlaku untuk pembuatan Data User baru.']]);
                }
                $this->assertHrSquadProvisionAuthority($actor, $accessRoleId);
            } else {
                $this->assertActorCanAssignAccess($actor, $accessRoleId, $accessLevelId);
            }
            $assignment = $this->ensureAccessAssignment($subject);
            $assignment->fill([
                'access_role_id' => $accessRoleId,
                'access_level_id' => $accessLevelId,
                'assigned_by_user_id' => $actor->id,
            ])->save();
            return $this->syncUserPermissions($subject);
        }, 3);
        $freshSubject = $subject->fresh([
            'employee.assignment.outlet',
            'outlet',
            'accessAssignment.role',
            'accessAssignment.level',
        ]) ?: $subject;
        $sync['hr_squad'] = $this->hrSquadWiring->ensureForUser($freshSubject, true);

        return $sync;
    }

    /**
     * ERP Finance V7 I11: atomic bulk role/level assignment.
     *
     * The access role and access level are authoritative Access Matrix dimensions.
     * A batch either commits completely or is rolled back. Each subject receives an
     * immutable before/after audit row using one shared batch id.
     */
    public function bulkUpdateUserAssignments(
        User $actor,
        array $userIds,
        ?string $accessRoleId,
        string $accessLevelMode,
        ?string $accessLevelId,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): array {
        $ids = collect($userIds)
            ->map(fn ($id) => trim((string) $id))
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            throw ValidationException::withMessages(['user_ids' => ['Pilih minimal satu user.']]);
        }
        if ($ids->count() > 100) {
            throw ValidationException::withMessages(['user_ids' => ['Bulk access maksimal 100 user per proses.']]);
        }

        $mode = strtoupper(trim($accessLevelMode));
        if (! in_array($mode, ['KEEP', 'CLEAR', 'SET'], true)) {
            throw ValidationException::withMessages(['access_level_mode' => ['Mode Access Level tidak valid.']]);
        }
        if ($accessRoleId === null && $mode === 'KEEP') {
            throw ValidationException::withMessages(['bulk' => ['Pilih Access Role atau Access Level yang akan diubah.']]);
        }
        if ($mode === 'SET' && ! $accessLevelId) {
            throw ValidationException::withMessages(['access_level_id' => ['Access Level wajib dipilih saat mode SET.']]);
        }
        if ($ids->contains((string) $actor->id)) {
            throw ValidationException::withMessages(['user_ids' => ['Akses akun yang sedang login tidak boleh diubah melalui bulk edit. Gunakan single edit untuk mencegah lockout tidak sengaja.']]);
        }

        $batchId = (string) Str::ulid();

        $result = DB::transaction(function () use ($actor, $ids, $accessRoleId, $mode, $accessLevelId, $batchId, $ipAddress, $userAgent) {
            ErpFixBugV1I01Hf02MatrixWriter::lockMatrixWrites();
            $subjects = User::query()
                ->with(['accessAssignment.role.userType', 'accessAssignment.level'])
                ->whereIn('id', $ids->all())
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (User $user) => (string) $user->id);

            if ($subjects->count() !== $ids->count()) {
                $missing = $ids->reject(fn ($id) => $subjects->has((string) $id))->values()->all();
                throw ValidationException::withMessages(['user_ids' => ['Ada user yang tidak ditemukan: '.implode(', ', $missing)]]);
            }

            $plans = [];
            $targetRoleIds = collect();
            $targetLevelIds = collect();

            foreach ($ids as $id) {
                /** @var User $subject */
                $subject = $subjects->get((string) $id);
                $assignment = $subject->accessAssignment ?: $this->ensureAccessAssignment($subject);
                $beforeRoleId = $assignment->access_role_id ? (string) $assignment->access_role_id : null;
                $beforeLevelId = $assignment->access_level_id ? (string) $assignment->access_level_id : null;
                $targetRoleId = $accessRoleId ?: $beforeRoleId;
                $targetLevelId = match ($mode) {
                    'CLEAR' => null,
                    'SET' => $accessLevelId,
                    default => $beforeLevelId,
                };

                if (! $targetRoleId) {
                    throw ValidationException::withMessages(['access_role_id' => ['User '.$subject->name.' tidak memiliki Access Role yang valid.']]);
                }

                $plans[(string) $id] = [
                    'subject' => $subject,
                    'assignment' => $assignment,
                    'before_role_id' => $beforeRoleId,
                    'before_level_id' => $beforeLevelId,
                    'target_role_id' => (string) $targetRoleId,
                    'target_level_id' => $targetLevelId ? (string) $targetLevelId : null,
                ];
                $targetRoleIds->push((string) $targetRoleId);
                if ($targetLevelId) {
                    $targetLevelIds->push((string) $targetLevelId);
                }
            }

            $roles = AccessRole::query()->with('userType')->whereIn('id', $targetRoleIds->unique()->all())->get()->keyBy(fn ($role) => (string) $role->id);
            $levels = $targetLevelIds->isNotEmpty()
                ? AccessLevel::query()->whereIn('id', $targetLevelIds->unique()->all())->get()->keyBy(fn ($level) => (string) $level->id)
                : collect();

            $comboKeys = collect($plans)->map(fn ($plan) => $plan['target_role_id'].'|'.($plan['target_level_id'] ?: '__NULL__'))->unique()->values();
            $permissionCounts = [];
            foreach ($comboKeys as $comboKey) {
                [$roleId, $levelKey] = explode('|', $comboKey, 2);
                $levelId = $levelKey === '__NULL__' ? null : $levelKey;
                $this->assertActorCanAssignAccess($actor, $roleId, $levelId);
                $permissionCounts[$comboKey] = $this->effectivePermissionNamesForAccess($roleId, $levelId)->count();
            }

            $syncGroups = [];
            $auditRows = [];
            $changed = [];
            $now = now();
            $hasAuditTable = Schema::hasTable('user_access_assignment_audits');

            foreach ($ids as $id) {
                $plan = $plans[(string) $id];
                /** @var User $subject */
                $subject = $plan['subject'];
                /** @var UserAccessAssignment $assignment */
                $assignment = $plan['assignment'];
                $targetRole = $roles->get($plan['target_role_id']);
                $targetLevel = $plan['target_level_id'] ? $levels->get($plan['target_level_id']) : null;

                if (! $targetRole) {
                    throw ValidationException::withMessages(['access_role_id' => ['Access Role target tidak ditemukan.']]);
                }
                if ($plan['target_level_id'] && ! $targetLevel) {
                    throw ValidationException::withMessages(['access_level_id' => ['Access Level target tidak ditemukan.']]);
                }

                $roleCode = strtoupper(trim((string) $targetRole->code));
                if (! in_array($roleCode, ['STAKEHOLDER', 'OBSERVER'], true) && trim((string) ($subject->nisj ?? '')) === '') {
                    throw ValidationException::withMessages([
                        'user_ids' => ['User '.$subject->name.' belum memiliki NISJ dan tidak dapat dipindah ke role operasional.'],
                    ]);
                }

                $beforeSnapshot = [
                    'role_id' => $plan['before_role_id'],
                    'role_code' => (string) ($assignment->role?->code ?? ''),
                    'role_name' => (string) ($assignment->role?->name ?? ''),
                    'level_id' => $plan['before_level_id'],
                    'level_code' => (string) ($assignment->level?->code ?? ''),
                    'level_name' => (string) ($assignment->level?->name ?? ''),
                ];

                $assignment->forceFill([
                    'access_role_id' => $plan['target_role_id'],
                    'access_level_id' => $plan['target_level_id'],
                    'assigned_by_user_id' => $actor->id,
                ])->save();

                $comboKey = $plan['target_role_id'].'|'.($plan['target_level_id'] ?: '__NULL__');
                $syncGroups[$comboKey] ??= [
                    'role_id' => $plan['target_role_id'],
                    'level_id' => $plan['target_level_id'],
                    'user_ids' => [],
                ];
                $syncGroups[$comboKey]['user_ids'][] = (string) $subject->id;

                $afterSnapshot = [
                    'role_id' => $plan['target_role_id'],
                    'role_code' => (string) $targetRole->code,
                    'role_name' => (string) $targetRole->name,
                    'level_id' => $plan['target_level_id'],
                    'level_code' => (string) ($targetLevel?->code ?? ''),
                    'level_name' => (string) ($targetLevel?->name ?? ''),
                    'permission_count' => (int) ($permissionCounts[$comboKey] ?? 0),
                ];

                if ($hasAuditTable) {
                    $auditRows[] = [
                        'id' => (string) Str::ulid(),
                        'batch_id' => $batchId,
                        'actor_user_id' => $actor->id,
                        'subject_user_id' => $subject->id,
                        'event' => 'BULK_ACCESS_UPDATE',
                        'before_access_role_id' => $plan['before_role_id'],
                        'before_access_level_id' => $plan['before_level_id'],
                        'after_access_role_id' => $plan['target_role_id'],
                        'after_access_level_id' => $plan['target_level_id'],
                        'before_snapshot' => json_encode($beforeSnapshot, JSON_UNESCAPED_SLASHES),
                        'after_snapshot' => json_encode($afterSnapshot, JSON_UNESCAPED_SLASHES),
                        'ip_address' => $ipAddress ? mb_substr($ipAddress, 0, 64) : null,
                        'user_agent' => $userAgent ? mb_substr($userAgent, 0, 500) : null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                $changed[] = [
                    'id' => (string) $subject->id,
                    'name' => (string) $subject->name,
                    'access_role_id' => $plan['target_role_id'],
                    'access_level_id' => $plan['target_level_id'],
                    'access_role' => [
                        'id' => (string) $targetRole->id,
                        'code' => (string) $targetRole->code,
                        'name' => (string) $targetRole->name,
                    ],
                    'user_type' => $targetRole->userType ? [
                        'id' => (string) $targetRole->userType->id,
                        'code' => (string) $targetRole->userType->code,
                        'name' => (string) $targetRole->userType->name,
                    ] : null,
                    'access_level' => $targetLevel ? [
                        'id' => (string) $targetLevel->id,
                        'code' => (string) $targetLevel->code,
                        'name' => (string) $targetLevel->name,
                    ] : null,
                ];
            }

            if (! empty($auditRows)) {
                DB::table('user_access_assignment_audits')->insert($auditRows);
            }

            // Synchronize permissions once per unique target combination, not once per user.
            foreach ($syncGroups as $group) {
                $this->syncUserIdsForAccessPlan($group['user_ids'], $group['role_id'], $group['level_id'], false, true);
            }

            return [
                'batch_id' => $batchId,
                'updated_count' => count($changed),
                'users' => $changed,
            ];
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $freshActor = User::query()->with(['roles', 'permissions'])->find($actor->id) ?: $actor;
        $result['current_actor_session'] = $this->currentSessionSnapshot($freshActor);

        return $result;
    }

    /**
     * ERP UPDATE V4 I05 — delegated onboarding, NOT portal/chamber access.
     * Human Resource staff with a visible Data Squad menu and Create/Edit right
     * may provision a new user in a different chamber. The account receives only
     * its own target role/level permissions from the unchanged Access Matrix.
     * The delegating staff member does not inherit those permissions.
     */
    private function assertHrSquadProvisionAuthority(User $actor, string $targetAccessRoleId): void
    {
        $targetRole = AccessRole::query()->find($targetAccessRoleId);
        if (! $targetRole || ! (bool) $targetRole->is_active) {
            throw ValidationException::withMessages(['access_role_id' => ['Access Role tujuan tidak aktif atau tidak ditemukan.']]);
        }

        $actorAssignment = $this->ensureAccessAssignment($actor);
        if (strtoupper(trim((string) ($actorAssignment->role?->code ?? ''))) === 'ADMIN') {
            return; // existing Administrator capability, no new privilege
        }

        $targetCode = strtoupper(trim((string) $targetRole->code));
        $targetSpatie = strtolower(trim((string) ($targetRole->spatie_role_name ?? '')));
        // An HR provisioner must not create privileged Administrator accounts.
        if (str_contains($targetCode, 'ADMIN') || in_array($targetCode, ['ROOT', 'SUPERUSER', 'SUPER_USER'], true)
            || in_array($targetSpatie, ['admin', 'administrator', 'super-admin', 'super_admin', 'superadmin', 'root'], true)) {
            throw ValidationException::withMessages(['access_role_id' => ['Hanya Administrator yang boleh membuat akun dengan hak Administrator.']]);
        }

        $access = $this->buildSessionAccess($actor);
        $allowed = collect($access['menus'] ?? [])->contains(static function (array $menu): bool {
            $matches = (string) ($menu['code'] ?? '') === 'hr-data-squad'
                || (string) ($menu['path'] ?? '') === '/human-resource/data-squad';
            return $matches && (string) ($menu['portal_code'] ?? '') === 'human-resource'
                && (bool) ($menu['can_view'] ?? false)
                && ((bool) ($menu['can_create'] ?? false) || (bool) ($menu['can_edit'] ?? false));
        });

        if (! $allowed) {
            throw ValidationException::withMessages([
                'access_role_id' => ['Akun Anda memerlukan akses View + Create/Edit pada Data Squad (Human Resource) untuk membuat Data User lintas chamber.'],
            ]);
        }
    }

    /**
     * Prevent privilege escalation by requiring the actor to already possess every
     * effective Matrix permission granted by the target Access Matrix combination.
     */
    public function assertActorCanAssignAccess(User $actor, string $accessRoleId, ?string $accessLevelId): void
    {
        $actorAssignment = $this->ensureAccessAssignment($actor);
        $actorRoleCode = strtoupper(trim((string) ($actorAssignment->role?->code ?? '')));
        $targetRole = AccessRole::query()->find($accessRoleId);

        if (! $targetRole) {
            throw ValidationException::withMessages(['access_role_id' => ['Access Role tidak ditemukan.']]);
        }

        $targetRoleCode = strtoupper(trim((string) $targetRole->code));
        if ($targetRoleCode === 'ADMIN' && $actorRoleCode !== 'ADMIN') {
            throw ValidationException::withMessages(['access_role_id' => ['Hanya Administrator yang dapat memberikan Access Role Administrator.']]);
        }

        if ($actorRoleCode === 'ADMIN') {
            return;
        }

        // HF02: User Management authorization is Matrix-based (I09). A stale
        // inherited grant cannot enlarge delegation, and a missing stale pivot
        // cannot shrink an explicitly authorized Matrix editor's delegation.
        $actorPermissionNames = collect($this->matrixPermissionNamesForUser($actor))->map(fn ($name) => (string) $name)->flip();
        $targetPermissionNames = $this->effectivePermissionNamesForAccess($accessRoleId, $accessLevelId);
        $missing = $targetPermissionNames->reject(fn ($name) => $actorPermissionNames->has((string) $name))->values();

        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages([
                'access_role_id' => ['Target Access Role/Level memiliki hak di luar akses actor: '.$missing->take(8)->implode(', ').($missing->count() > 8 ? ', ...' : '')],
            ]);
        }
    }

    private function effectivePermissionNamesForAccess(string $roleId, ?string $levelId): \Illuminate\Support\Collection
    {
        // HF02: preview the same exact role/level menu + portal resolution used
        // by real saves. No Spatie role permission union and no writes.
        $role = AccessRole::query()->with('userType')->findOrFail($roleId);
        $level = $levelId === null ? null : AccessLevel::query()->findOrFail($levelId);
        $assignment = new UserAccessAssignment(['access_role_id' => $roleId, 'access_level_id' => $levelId]);
        $assignment->setRelation('role', $role);
        $assignment->setRelation('level', $level);
        $access = $this->buildSessionAccess(new User(), $assignment, true);
        $names = \App\Services\Security\ErpFixBugV1I01Hf02MatrixPlan::namesFromSnapshot($access);
        // A preview has no persisted user identity. Use the visible Matrix
        // candidates for a conservative delegation check; the actual writer
        // still runs the existing exact-user approval normalization.
        return collect(\App\Domain\PurchasingV2\ErpV8I03Hf06ApprovalPermissionNormalizer::reconcile(
            $names, $names, (string) $role->code, (string) ($level?->code ?? '')
        ));
    }

    public function upsertPortalPermissions(string $roleId, ?string $levelId, array $rows): int
    {
        if (empty($rows)) {
            return 0;
        }

        return DB::transaction(function () use ($roleId, $levelId, $rows) {
            ErpFixBugV1I01Hf02MatrixWriter::lockMatrixWrites();
            $portalIds = collect($rows)->pluck('portal_id')->filter()->unique()->values();
            $existing = AccessRolePortalPermission::query()
                ->where('access_role_id', $roleId)
                ->when($levelId === null || $levelId === '', fn ($query) => $query->whereNull('access_level_id'), fn ($query) => $query->where('access_level_id', $levelId))
                ->whereIn('portal_id', $portalIds->all())
                ->get()
                ->keyBy('portal_id');
            $now = now();

            $payload = collect($rows)->map(function (array $row) use ($roleId, $levelId, $existing, $now) {
                $current = $existing->get($row['portal_id']);
                return [
                    'id' => $current?->id ?: (string) Str::ulid(),
                    'access_role_id' => $roleId,
                    'access_level_id' => $levelId ?: null,
                    'portal_id' => $row['portal_id'],
                    'can_view' => (bool) ($row['can_view'] ?? false),
                    'created_at' => $current?->created_at ?: $now,
                    'updated_at' => $now,
                ];
            })->values()->all();

            // ERP-PERMISSION-V1-I05: failed authorization/pivot reconciliation
            // must not leave the Access Matrix partially committed.
            DB::table('access_role_portal_permissions')->upsert(
                $payload,
                ['id'],
                ['can_view', 'updated_at']
            );

            return $this->syncUsersForAccessScope($roleId, $levelId);
        }, 3);
    }

    public function upsertMenuPermissions(string $roleId, ?string $levelId, array $rows): int
    {
        if (empty($rows)) {
            return 0;
        }

        return DB::transaction(function () use ($roleId, $levelId, $rows) {
            ErpFixBugV1I01Hf02MatrixWriter::lockMatrixWrites();
            // I10-HF01: policy-only catalog rows have one dimension: Edit grants
            // the named approval/override permission. View/Create/Delete must
            // never expose a synthetic card or grant unrelated capabilities.
            // Validate server-side: UI checkbox restrictions are not a security gate.
            $candidateIds = collect($rows)->pluck('menu_id')->filter()->unique()->values()->all();
            $policyIds = AccessMenu::query()->whereIn('id', $candidateIds)
                ->get(['id', 'path'])
                ->filter(static fn (AccessMenu $menu): bool => ErpFixV1I10LegacyMatrixCatalog::isPolicyPath((string) $menu->path))
                ->pluck('id')->map(static fn ($id): string => (string) $id)->flip();
            foreach ($rows as $row) {
                if (! $policyIds->has((string) ($row['menu_id'] ?? ''))) continue;
                if (! empty($row['can_view']) || ! empty($row['can_create']) || ! empty($row['can_delete'])) {
                    throw ValidationException::withMessages([
                        'rows' => ['Policy-only Matrix: hanya Edit yang dapat diaktifkan untuk approval/override legacy.'],
                    ]);
                }
            }

            // ERP V8 I08: reject newly written cross-chamber approval Matrix grants,
            // including direct API calls and bulk writes. Existing grants remain
            // untouched until an admin intentionally edits/cleans them.
            app(\App\Domain\PurchasingV2\ErpV8I08ApprovalMatrixWritePolicy::class)
                ->assertRows($roleId, $levelId, $rows);

            $menuIds = collect($rows)->pluck('menu_id')->filter()->unique()->values();
            $existing = AccessRoleMenuPermission::query()
                ->where('access_role_id', $roleId)
                ->when($levelId === null || $levelId === '', fn ($query) => $query->whereNull('access_level_id'), fn ($query) => $query->where('access_level_id', $levelId))
                ->whereIn('menu_id', $menuIds->all())
                ->get()
                ->keyBy('menu_id');
            $now = now();

            $payload = collect($rows)->map(function (array $row) use ($roleId, $levelId, $existing, $now) {
                $current = $existing->get($row['menu_id']);
                return [
                    'id' => $current?->id ?: (string) Str::ulid(),
                    'access_role_id' => $roleId,
                    'access_level_id' => $levelId ?: null,
                    'menu_id' => $row['menu_id'],
                    'can_view' => (bool) ($row['can_view'] ?? false),
                    'can_create' => (bool) ($row['can_create'] ?? false),
                    'can_edit' => (bool) ($row['can_edit'] ?? false),
                    'can_delete' => (bool) ($row['can_delete'] ?? false),
                    'created_at' => $current?->created_at ?: $now,
                    'updated_at' => $now,
                ];
            })->values()->all();

            // ERP-PERMISSION-V1-I05: failed authorization/pivot reconciliation
            // must not leave the Access Matrix partially committed.
            DB::table('access_role_menu_permissions')->upsert(
                $payload,
                ['id'],
                ['can_view', 'can_create', 'can_edit', 'can_delete', 'updated_at']
            );

            return $this->syncUsersForAccessScope($roleId, $levelId);
        }, 3);
    }

    /**
     * HOTFIX I11.01: synchronize Spatie pivots set-based per Access Matrix scope.
     * A base-role edit can affect level users through inheritance, therefore base
     * edits are synchronized per actual level group instead of only NULL-level users.
     */
    public function syncUsersForAccessScope(string $roleId, ?string $levelId): int
    {
        return DB::transaction(function () use ($roleId, $levelId) {
            ErpFixBugV1I01Hf02MatrixWriter::lockMatrixWrites();
            $assignments = UserAccessAssignment::query()
                ->where('access_role_id', $roleId)
                ->when($levelId !== null && $levelId !== '', fn ($query) => $query->where('access_level_id', $levelId))
                ->get(['user_id', 'access_level_id']);

            if ($assignments->isEmpty()) {
                return 0;
            }

            $groups = $assignments->groupBy(fn ($assignment) => $assignment->access_level_id ? (string) $assignment->access_level_id : '__NULL__');
            foreach ($groups as $levelKey => $group) {
                $actualLevelId = $levelKey === '__NULL__' ? null : $levelKey;
                $this->syncUserIdsForAccessPlan(
                    $group->pluck('user_id')->map(fn ($id) => (string) $id)->values()->all(),
                    $roleId,
                    $actualLevelId,
                    false,
                );
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return $assignments->count();
        }, 3);
    }

    private function syncUserIdsForAccessPlan(array $userIds, string $roleId, ?string $levelId,
        bool $forgetPermissionCache = true, bool $reassignRole = false): int
    {
        $ids = collect($userIds)->map(fn ($id) => (string) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) return 0;
        // HF02: exact role+level group. Every explicit Matrix save also brings
        // each affected user's role identity and direct permissions to Matrix parity.
        $probeUser = User::query()->findOrFail((string) $ids->first());
        $assignment = $this->ensureAccessAssignment($probeUser);
        if ((string) $assignment->access_role_id !== $roleId
            || (string) ($assignment->access_level_id ?? '') !== (string) ($levelId ?? '')) {
            throw new \RuntimeException('Matrix probe assignment mismatched requested scope.');
        }
        $access = $this->buildSessionAccess($probeUser, $assignment);
        $names = $this->permissionNamesFromAccessSnapshot($access, $assignment)->all();
        app(\App\Services\Security\ErpFixBugV1I01Hf02MatrixWriter::class)
            ->reconcile($ids->all(), $roleId, $levelId, $names, $reassignRole);
        if ($forgetPermissionCache) app(PermissionRegistrar::class)->forgetCachedPermissions();
        return $ids->count();
    }


    /** Data Squad-only entry point: existing User Management stays protected. */
    public function createUserForHrSquad(User $actor, array $payload): array
    {
        return $this->createUser($actor, $payload, true);
    }

    public function createUser(User $actor, array $payload, bool $hrSquadProvision = false): array
    {
        return DB::transaction(function () use ($actor, $payload, $hrSquadProvision) {
            ErpFixBugV1I01Hf02MatrixWriter::lockMatrixWrites();
            $targetNisj = $this->nullableString($payload['nisj'] ?? null);
            $matchingEmployee = $targetNisj !== null
                ? Employee::query()->whereRaw('LOWER(TRIM(`nisj`)) = ?', [mb_strtolower(trim($targetNisj))])->lockForUpdate()->first()
                : null;
            if ($matchingEmployee && $matchingEmployee->user_id) {
                // An employee cannot be silently transferred between login accounts.
                // Callers must wire the existing user via NISJ instead.
                $owner = User::query()->find((string) $matchingEmployee->user_id);
                if ($owner) {
                    throw ValidationException::withMessages([
                        'nisj' => ['Employee/NISJ sudah dimiliki akun '.($owner->username ?: $owner->id).'. Hubungkan user existing, jangan membuat employee kedua.'],
                    ]);
                }
            }
            $subject = User::query()->create([
                'name' => trim((string) ($payload['name'] ?? '')),
                'email' => strtolower(trim((string) ($payload['email'] ?? ''))),
                'username' => trim((string) ($payload['username'] ?? '')),
                'nisj' => $this->nullableString($payload['nisj'] ?? null),
                'outlet_id' => $this->nullableString($payload['outlet_id'] ?? null),
                'password' => (string) ($payload['password'] ?? ''),
                'is_active' => (bool) ($payload['is_active'] ?? true),
            ]);

            $employee = null;
            $assignmentTitle = $this->nullableString($payload['assignment_role_title'] ?? null);
            $targetOutletId = $this->nullableString($payload['outlet_id'] ?? null);
            $needsEmployee = $assignmentTitle !== null || $targetOutletId !== null || $targetNisj !== null;

            if ($needsEmployee) {
                if ($matchingEmployee) {
                    // I07: I04 may already have created this employee with a valid
                    // Personalia assignment. Claim the orphan row; preserve its history.
                    $employee = $matchingEmployee;
                    $employee->user_id = $subject->id;
                    $employee->full_name = $employee->full_name ?: $subject->name;
                    $employee->nickname = $employee->nickname ?: $subject->name;
                    $employee->save();
                } else {
                    $employee = Employee::query()->create([
                        'user_id' => $subject->id,
                        'assignment_id' => null,
                        'nisj' => $targetNisj,
                        'full_name' => $subject->name,
                        'nickname' => $subject->name,
                        'employment_status' => 'manual',
                    ]);
                }
            }

            if ($employee && ($assignmentTitle !== null || $targetOutletId !== null)) {
                // Existing Personalia assignments are authoritative and must not
                // be duplicated when auto-provisioning a Squad login account.
                $current = $employee->assignment;
                if ($current && (string) $current->employee_id !== (string) $employee->id) {
                    throw ValidationException::withMessages(['assignment' => ['Pointer assignment employee tidak cocok; perlu audit Personalia.']]);
                }
                if (! $current) {
                    $current = Assignment::query()->where('employee_id', $employee->id)
                        ->where('is_primary', true)->orderByDesc('created_at')->first();
                }
                if (! $current && $matchingEmployee) {
                    $historical = Assignment::query()->where('employee_id', $employee->id)
                        ->orderByDesc('created_at')->limit(2)->get();
                    if ($historical->count() > 1) {
                        throw ValidationException::withMessages(['assignment' => ['Employee memiliki lebih dari satu assignment tanpa penanda utama. Periksa Personalia.']]);
                    }
                    $current = $historical->first();
                }
                if (! $current) {
                    $current = Assignment::query()->create([
                        'employee_id' => $employee->id,
                        'outlet_id' => $targetOutletId,
                        'role_title' => $assignmentTitle,
                        'is_primary' => true,
                        'status' => 'manual',
                    ]);
                }
                if ((string) ($employee->assignment_id ?? '') !== (string) $current->id) {
                    $employee->assignment_id = $current->id;
                    $employee->save();
                }
            }

            $this->ensureAccessAssignment($subject);
            $sync = $this->updateUserAssignment(
                $actor,
                $subject,
                (string) ($payload['access_role_id'] ?? ''),
                $this->nullableString($payload['access_level_id'] ?? null),
                $hrSquadProvision,
            );

            $subject->refresh()->loadMissing([
                'employee.assignment.outlet',
                'outlet',
                'roles',
                'accessAssignment.role.userType',
                'accessAssignment.level',
            ]);

            return [
                'user' => $subject,
                'subject_access' => $sync['access'] ?? null,
                'subject_permissions' => $sync['permissions'] ?? [],
                'hr_squad' => $sync['hr_squad'] ?? null,
                'current_actor_session' => $this->currentSessionSnapshot($actor),
            ];
        });
    }


    public function updateUserProfile(User $actor, User $subject, array $payload): array
    {
        return DB::transaction(function () use ($actor, $subject, $payload) {
            $userUpdates = [
                'username' => trim((string) ($payload['username'] ?? $subject->username ?? '')),
                'nisj' => $this->nullableString($payload['nisj'] ?? $subject->nisj),
                'outlet_id' => $this->nullableString($payload['outlet_id'] ?? $subject->outlet_id),
            ];

            // Password is optional on Edit Profile. The controller already validates
            // min:8 + confirmed; only persist it when the user actually supplied one.
            // User::casts() uses Laravel's `hashed` cast, so assigning the plain value
            // here stores a bcrypt/argon hash instead of the raw password.
            $newPassword = $payload['password'] ?? null;
            if (is_string($newPassword) && $newPassword !== '') {
                $userUpdates['password'] = $newPassword;
            }

            $subject->fill($userUpdates);
            $subject->save();

            $employee = $subject->employee;
            $assignmentTitle = $this->nullableString($payload['assignment_role_title'] ?? null);
            $targetOutletId = $this->nullableString($payload['outlet_id'] ?? $subject->outlet_id);
            $needsEmployee = $employee || $assignmentTitle !== null || $targetOutletId !== null || $this->nullableString($payload['nisj'] ?? null) !== null;

            if (! $employee && $needsEmployee) {
                $nisj = $this->nullableString($payload['nisj'] ?? $subject->nisj);
                $found = $nisj !== null ? Employee::query()
                    ->whereRaw('LOWER(TRIM(`nisj`)) = ?', [mb_strtolower(trim($nisj))])->lockForUpdate()->first() : null;
                if ($found && $found->user_id && (string) $found->user_id !== (string) $subject->id) {
                    throw ValidationException::withMessages(['nisj' => ['NISJ employee sudah terhubung dengan akun lain.']]);
                }
                if ($found) {
                    $employee = $found;
                    $employee->user_id = $subject->id;
                    $employee->save();
                } else {
                    $employee = Employee::query()->create([
                        'user_id' => $subject->id,
                        'assignment_id' => null,
                        'nisj' => $nisj,
                        'full_name' => $subject->name,
                        'nickname' => $subject->name,
                        'employment_status' => 'manual',
                    ]);
                }
            }

            if ($employee) {
                $employee->fill([
                    'nisj' => $this->nullableString($payload['nisj'] ?? $subject->nisj),
                    'full_name' => $employee->full_name ?: $subject->name,
                    'nickname' => $employee->nickname ?: $subject->name,
                ]);
                $employee->save();

                $assignment = $employee->assignment;
                if (! $assignment && ($assignmentTitle !== null || $targetOutletId !== null)) {
                    $assignment = Assignment::query()->create([
                        'employee_id' => $employee->id,
                        'outlet_id' => $targetOutletId,
                        'role_title' => $assignmentTitle,
                        'is_primary' => true,
                        'status' => 'manual',
                    ]);
                    $employee->assignment_id = $assignment->id;
                    $employee->save();
                } elseif ($assignment) {
                    $assignment->fill([
                        'outlet_id' => $targetOutletId,
                        'role_title' => $assignmentTitle,
                        'is_primary' => true,
                        'status' => $assignment->status ?: 'manual',
                    ]);
                    $assignment->save();
                }
            }

            $subject->refresh()->loadMissing([
                'employee.assignment.outlet',
                'outlet',
                'roles',
                'accessAssignment.role.userType',
                'accessAssignment.level',
            ]);

            $hrSquad = $this->hrSquadWiring->ensureForUser($subject, true);

            return [
                'user' => $subject,
                'hr_squad' => $hrSquad,
                'current_actor_session' => $this->currentSessionSnapshot($actor),
            ];
        });
    }


    public function updateStakeholderObserverScope(User $actor, User $subject, string $roleCode, array $outletIds): array
    {
        $roleCode = strtoupper(trim($roleCode));
        if (! in_array($roleCode, ['STAKEHOLDER', 'OBSERVER'], true)) {
            throw new \InvalidArgumentException('Role scope hanya mendukung STAKEHOLDER atau OBSERVER.');
        }

        return DB::transaction(function () use ($actor, $subject, $roleCode, $outletIds) {
            ErpFixBugV1I01Hf02MatrixWriter::lockMatrixWrites();
            $role = AccessRole::query()->where('code', $roleCode)->firstOrFail();
            $level = AccessLevel::query()->where('code', 'DEFAULT')->first() ?: AccessLevel::query()->first();

            $cleanOutletIds = Outlet::query()
                ->whereIn('id', array_values(array_filter(array_map(fn ($id) => trim((string) $id), $outletIds))))
                ->orderBy('name')
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->values()
                ->all();

            if (count($cleanOutletIds) === 0) {
                throw new \InvalidArgumentException('Minimal pilih satu outlet scope.');
            }


            $sync = $this->updateUserAssignment(
                $actor,
                $subject,
                (string) $role->id,
                $level?->id ? (string) $level->id : null,
            );

            $portalCode = $this->reportPortalCodeForStakeholderObserverRole($roleCode);

            UserReportOutletAssignment::query()
                ->where('user_id', (string) $subject->id)
                ->whereIn('portal_code', ['omzet-report', 'sales-report'])
                ->delete();

            foreach ($cleanOutletIds as $outletId) {
                UserReportOutletAssignment::query()->updateOrCreate(
                    [
                        'user_id' => (string) $subject->id,
                        'portal_code' => $portalCode,
                        'outlet_id' => (string) $outletId,
                    ],
                    []
                );
            }

            $fresh = $subject->fresh([
                'employee.assignment.outlet',
                'outlet',
                'roles',
                'accessAssignment.role.userType',
                'accessAssignment.level',
                'reportOutletAssignments.outlet',
            ]);

            return [
                'user' => $fresh,
                'subject_access' => $sync['access'] ?? null,
                'subject_permissions' => $sync['permissions'] ?? [],
                'current_actor_session' => $this->currentSessionSnapshot($actor),
            ];
        });
    }

    public function reportPortalCodeForStakeholderObserverRole(string $roleCode): string
    {
        return strtoupper(trim($roleCode)) === 'OBSERVER' ? 'sales-report' : 'omzet-report';
    }
    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);
        return $trimmed === '' ? null : $trimmed;
    }

    public function listUsers(): Collection
    {
        return User::query()->with(['accessAssignment.role.userType', 'accessAssignment.level', 'roles', 'outlet'])->orderBy('name')->get();
    }

    public function currentSessionSnapshot(User $user, ?array $prebuiltAccess = null): array
    {
        return $this->getSessionSnapshot($user, $prebuiltAccess);
    }

    public function currentPosSessionSnapshot(User $user): array
    {
        $snapshot = $this->getSessionSnapshot($user);

        return [
            'permissions' => collect($snapshot['permissions'] ?? [])->filter()->map(fn ($value) => (string) $value)->unique()->values()->all(),
            'access' => $this->compactPosRuntimeAccess($snapshot['access'] ?? ['portals' => [], 'menus' => []]),
            'visible_backoffice_portals' => [],
            'can_edit_user_management' => false,
            'report_access' => ['portals' => []],
        ];
    }

    /** HF01: existing assignment + actual web grants; no catalog or pivot writes. */
    public function authorizedPosLoginSnapshotA01Hf01(User $user): ?array
    {
        if (! (bool) $user->is_active) return null;
        $matches = UserAccessAssignment::query()->with(['role.userType', 'level'])
            ->where('user_id', $user->getKey())->limit(2)->get();
        if ($matches->count() !== 1) return null;
        $assignment = $matches->first();
        if (! (bool) ($assignment->role?->is_active ?? false)
            || ($assignment->access_level_id !== null && ! (bool) ($assignment->level?->is_active ?? false))) return null;
        $access = $this->buildSessionAccess($user, $assignment, true);
        $desired = $this->permissionNamesFromAccessSnapshot($access, $assignment)->all();
        $effective = $user->getAllPermissions()->filter(fn ($permission) => (string) $permission->guard_name === 'web')
            ->pluck('name')->all();
        $permissions = \App\Support\PosLoginPermissionA01Hf01::authorized($desired, $effective);
        if ($permissions === null) return null;
        return [
            'permissions' => $permissions,
            'access' => $this->compactPosRuntimeAccess($access),
            'visible_backoffice_portals' => [],
            'can_edit_user_management' => false,
            'report_access' => ['portals' => []],
        ];
    }

    protected function compactPosRuntimeAccess(array $access): array
    {
        $menus = collect($access['menus'] ?? [])
            ->filter(function ($menu) {
                $path = trim((string) ($menu['path'] ?? ''));
                if ($path === '') {
                    return false;
                }

                $hasAnyPermission = !empty($menu['can_view'])
                    || !empty($menu['can_create'])
                    || !empty($menu['can_edit'])
                    || !empty($menu['can_delete']);

                if (! $hasAnyPermission) {
                    return false;
                }

                return str_starts_with($path, '/c/') || $path === '/sales';
            })
            ->map(fn ($menu) => [
                'id' => isset($menu['id']) ? (string) $menu['id'] : null,
                'code' => (string) ($menu['code'] ?? ''),
                'name' => (string) ($menu['name'] ?? ($menu['code'] ?? '')),
                'path' => (string) ($menu['path'] ?? ''),
                'portal_id' => isset($menu['portal_id']) && $menu['portal_id'] !== null ? (string) $menu['portal_id'] : null,
                'portal_code' => (string) ($menu['portal_code'] ?? ''),
                'portal_name' => (string) ($menu['portal_name'] ?? ''),
                'can_view' => (bool) ($menu['can_view'] ?? false),
                'can_create' => (bool) ($menu['can_create'] ?? false),
                'can_edit' => (bool) ($menu['can_edit'] ?? false),
                'can_delete' => (bool) ($menu['can_delete'] ?? false),
                'permission_view' => isset($menu['permission_view']) ? (string) $menu['permission_view'] : null,
            ])
            ->unique(fn ($menu) => strtolower((string) ($menu['path'] ?? '')) . '|' . strtolower((string) ($menu['code'] ?? '')))
            ->values()
            ->all();

        return [
            'portals' => [],
            'menus' => $menus,
        ];
    }

    public function buildPosUserPayload(User $user, array $authContext = []): array
    {
        $user->loadMissing(['roles', 'employee.assignment.outlet', 'outlet']);

        $employee = $user->employee;
        $assignment = $employee?->assignment;
        $resolvedOutlet = $assignment?->outlet ?: $user->outlet;
        $resolvedTimezone = (string) ($authContext['resolved_outlet_timezone'] ?? $resolvedOutlet?->timezone ?? 'Asia/Jakarta');

        return [
            'id' => (string) $user->id,
            'name' => (string) $user->name,
            'nisj' => $user->nisj ? (string) $user->nisj : ($employee?->nisj ? (string) $employee->nisj : null),
            'username' => $user->username ? (string) $user->username : null,
            'email' => (string) $user->email,
            'is_active' => (bool) ($user->is_active ?? true),
            'pos_delete_bill_pin' => preg_replace('/\D+/', '', (string) ($resolvedOutlet?->pos_delete_bill_pin ?: '0341')) ?: '0341',
            'delete_open_bill_pin' => preg_replace('/\D+/', '', (string) ($resolvedOutlet?->pos_delete_bill_pin ?: '0341')) ?: '0341',
            'outlet_id' => $resolvedOutlet?->id ? (string) $resolvedOutlet->id : null,
            'outlet_code' => $resolvedOutlet?->code ? (string) $resolvedOutlet->code : null,
            'outlet_type' => $resolvedOutlet?->type ? (string) $resolvedOutlet->type : null,
            'timezone' => $resolvedTimezone,
            'resolved_outlet_timezone' => $resolvedTimezone,
            'scope_locked' => (bool) ($authContext['scope_locked'] ?? false),
            'can_adjust_scope' => (bool) ($authContext['can_adjust_scope'] ?? false),
            'outlet' => $resolvedOutlet ? [
                'id' => (string) $resolvedOutlet->id,
                'code' => (string) $resolvedOutlet->code,
                'name' => (string) $resolvedOutlet->name,
                'type' => (string) ($resolvedOutlet->type ?? 'outlet'),
                'timezone' => (string) ($resolvedOutlet->timezone ?? 'Asia/Jakarta'),
                'pos_delete_bill_pin' => preg_replace('/\D+/', '', (string) ($resolvedOutlet?->pos_delete_bill_pin ?: '0341')) ?: '0341',
                'delete_open_bill_pin' => preg_replace('/\D+/', '', (string) ($resolvedOutlet?->pos_delete_bill_pin ?: '0341')) ?: '0341',
            ] : null,
            'assignment' => $assignment ? [
                'id' => (string) $assignment->id,
                'role_title' => $assignment->role_title,
                'status' => $assignment->status,
                'is_primary' => (bool) $assignment->is_primary,
                'outlet_id' => $assignment->outlet_id ? (string) $assignment->outlet_id : null,
                'outlet_code' => $assignment->outlet?->code ? (string) $assignment->outlet->code : null,
                'outlet_name' => $assignment->outlet?->name ? (string) $assignment->outlet->name : null,
            ] : null,
            'auth_context' => $authContext,
            'roles' => $user->roles?->pluck('name')->values()->all() ?? [],
        ];
    }

    protected function compactSessionAccess(array $access): array
    {
        $portals = collect($access['portals'] ?? [])
            ->filter(fn ($portal) => !empty($portal['can_view']))
            ->map(fn ($portal) => [
                'id' => isset($portal['id']) ? (string) $portal['id'] : null,
                'code' => (string) ($portal['code'] ?? ''),
                'name' => (string) ($portal['name'] ?? ($portal['code'] ?? '')),
                'can_view' => true,
            ])
            ->values()
            ->all();

        $menus = collect($access['menus'] ?? [])
            ->filter(function ($menu) {
                return !empty($menu['can_view'])
                    || !empty($menu['can_create'])
                    || !empty($menu['can_edit'])
                    || !empty($menu['can_delete']);
            })
            ->map(fn ($menu) => [
                'id' => isset($menu['id']) ? (string) $menu['id'] : null,
                'code' => (string) ($menu['code'] ?? ''),
                'name' => (string) ($menu['name'] ?? ($menu['code'] ?? '')),
                'path' => (string) ($menu['path'] ?? ''),
                'portal_id' => isset($menu['portal_id']) && $menu['portal_id'] !== null ? (string) $menu['portal_id'] : null,
                'portal_code' => (string) ($menu['portal_code'] ?? ''),
                'can_view' => (bool) ($menu['can_view'] ?? false),
                'can_create' => (bool) ($menu['can_create'] ?? false),
                'can_edit' => (bool) ($menu['can_edit'] ?? false),
                'can_delete' => (bool) ($menu['can_delete'] ?? false),
            ])
            ->values()
            ->all();

        return [
            'role' => $access['role'] ?? null,
            'user_type' => $access['user_type'] ?? null,
            'level' => $access['level'] ?? null,
            'portals' => $portals,
            'menus' => $menus,
        ];
    }

    public function getSessionSnapshot(User $user, ?array $prebuiltAccess = null): array
    {
        $access = $prebuiltAccess ?? $this->buildSessionAccess($user, null, true);
        $permissions = $user->getAllPermissions()->pluck('name')->values()->all();
        $visiblePortals = collect($access['portals'] ?? [])
            ->filter(fn ($portal) => !empty($portal['can_view']))
            ->map(fn ($portal) => Arr::only($portal, ['id', 'code', 'name']))
            ->values()
            ->all();

        return [
            'permissions' => $permissions,
            'access' => $access,
            'visible_backoffice_portals' => $visiblePortals,
            'can_edit_user_management' => in_array('user_management.edit', $permissions, true),
            'report_access' => $this->reportPortalAccess->snapshot($user),
        ];
    }

    public function ensureMastersReady(): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }

        $guard = 'web';
        $mappedSpatieRoles = AccessRole::query()
            ->whereNotNull('spatie_role_name')
            ->where('spatie_role_name', '!=', '')
            ->pluck('spatie_role_name')
            ->map(fn ($name) => strtolower(trim((string) $name)))
            ->filter()
            ->unique()
            ->values();
        $availableSpatieRoleCount = $mappedSpatieRoles->isEmpty()
            ? 0
            : SpatieRole::query()->where('guard_name', $guard)->whereIn('name', $mappedSpatieRoles->all())->count();
        $spatieRolesReady = $mappedSpatieRoles->isEmpty() || $availableSpatieRoleCount === $mappedSpatieRoles->count();

        $requiredPortalCodes = collect(UserManagementCatalog::portals())
            ->pluck('code')
            ->push('pos')
            ->map(fn ($code) => strtolower(trim((string) $code)))
            ->filter()
            ->unique()
            ->values();
        $canonicalPortalsReady = $requiredPortalCodes->isEmpty()
            || AccessPortal::query()->whereIn('code', $requiredPortalCodes->all())->count() === $requiredPortalCodes->count();

        $requiredMenuCodes = collect(UserManagementCatalog::menus())
            ->pluck('code')
            ->map(fn ($code) => strtolower(trim((string) $code)))
            ->filter()
            ->unique()
            ->values();
        $canonicalMenusReady = $requiredMenuCodes->isEmpty()
            || AccessMenu::query()->whereIn('code', $requiredMenuCodes->all())->count() === $requiredMenuCodes->count();

        $ready = AccessRole::query()->where('code', 'ADMIN')->exists()
            && AccessLevel::query()->exists()
            && $canonicalPortalsReady
            && $canonicalMenusReady
            && $spatieRolesReady;

        if (! $ready) {
            $this->ensureMasters();
            $ready = true;
        }
    }

    public function ensureMasters(): void
    {
        AccessUserType::query()->firstOrCreate(['code' => 'BACKOFFICE'], ['name' => 'Backoffice', 'description' => 'Portal backoffice', 'is_active' => true]);
        AccessUserType::query()->firstOrCreate(['code' => 'POS'], ['name' => 'POS', 'description' => 'Login POS', 'is_active' => true]);

        $userTypes = AccessUserType::query()->get()->keyBy('code');
        $roleSeeds = [
            ['code' => 'ADMIN', 'user_type' => 'BACKOFFICE', 'name' => 'Administrator', 'spatie_role_name' => 'admin'],
            ['code' => 'MANAGER', 'user_type' => 'BACKOFFICE', 'name' => 'Manager', 'spatie_role_name' => 'manager'],
            ['code' => 'WAREHOUSE', 'user_type' => 'BACKOFFICE', 'name' => 'Warehouse', 'spatie_role_name' => 'warehouse'],
            ['code' => 'STAKEHOLDER', 'user_type' => 'BACKOFFICE', 'name' => 'Stakeholder', 'spatie_role_name' => 'stakeholder'],
            ['code' => 'OBSERVER', 'user_type' => 'BACKOFFICE', 'name' => 'Observer', 'spatie_role_name' => 'observer'],
            ['code' => 'CASHIER', 'user_type' => 'POS', 'name' => 'Cashier', 'spatie_role_name' => 'cashier'],
            ['code' => 'SQUAD_DEFAULT', 'user_type' => 'BACKOFFICE', 'name' => 'Squad Default', 'spatie_role_name' => 'cashier'],
        ];
        foreach ($roleSeeds as $seed) {
            AccessRole::query()->updateOrCreate(
                ['code' => $seed['code']],
                [
                    'user_type_id' => $userTypes[$seed['user_type']]->id ?? null,
                    'name' => $seed['name'],
                    'description' => $seed['name'],
                    'spatie_role_name' => $seed['spatie_role_name'],
                    'is_active' => true,
                ]
            );
        }

        // ERP POS FINAL I07-HF02: Access Matrix can only synchronize an
        // Access Role when its referenced Spatie role exists. Production
        // databases that were migrated without re-running AuthSeeder could
        // otherwise fail with "Spatie role cashier belum tersedia". Keep the
        // role identity self-healing; concrete permissions remain governed by
        // the Access Matrix and direct permission synchronization below.
        $guard = 'web';
        AccessRole::query()
            ->whereNotNull('spatie_role_name')
            ->where('spatie_role_name', '!=', '')
            ->pluck('spatie_role_name')
            ->map(fn ($name) => strtolower(trim((string) $name)))
            ->filter()
            ->unique()
            ->each(fn ($name) => SpatieRole::findOrCreate((string) $name, $guard));

        foreach ([
            ['code' => 'HQ', 'name' => 'Head Office'],
            ['code' => 'OUTLET', 'name' => 'Outlet'],
            ['code' => 'DEFAULT', 'name' => 'Default'],
        ] as $seed) {
            AccessLevel::query()->updateOrCreate(
                ['code' => $seed['code']],
                ['name' => $seed['name'], 'description' => $seed['name'], 'is_active' => true]
            );
        }

        foreach (array_merge(UserManagementCatalog::portals(), [
            ['code' => 'pos', 'name' => 'POS', 'description' => 'Portal POS', 'sort_order' => 15],
        ]) as $portalSeed) {
            AccessPortal::query()->updateOrCreate(
                ['code' => $portalSeed['code']],
                [
                    'name' => $portalSeed['name'],
                    'description' => $portalSeed['description'],
                    'sort_order' => $portalSeed['sort_order'],
                    'is_active' => true,
                ]
            );
        }

        $this->syncCanonicalAccessMenus();
        // ERP-FIX-V1-I02: only explicit Access Matrix edits may grant Console
        // View/Process. POS master provisioning must not seed admin entitlements.
    }

    private function syncCanonicalAccessMenus(): void
    {
        $portalMap = AccessPortal::query()->pluck('id', 'code');
        if ($portalMap->isEmpty()) {
            return;
        }

        $menuSeeds = array_map(fn (array $seed) => $seed + ['legacy_codes' => []], UserManagementCatalog::menus());
        $menuSeeds = array_merge($menuSeeds, [
            [
                'portal_code' => 'pos',
                'code' => 'pos-offline-transactions',
                'legacy_codes' => ['sales-offline-sync', 'offline-transactions'],
                'name' => 'Unsync Transactions',
                'path' => '/c/offline-transactions',
                'sort_order' => 35,
                'permission_view' => 'pos.offline_sync.view',
            ],
            [
                'portal_code' => 'pos',
                'code' => 'pos-dashboard',
                'legacy_codes' => ['cashier-dashboard'],
                'name' => 'Dashboard',
                'path' => '/c/dashboard',
                'sort_order' => 10,
                'permission_view' => 'pos.checkout',
            ],
            [
                'portal_code' => 'pos',
                'code' => 'pos-provision',
                'legacy_codes' => ['sales-provision', 'cashier-provision'],
                'name' => 'Provision',
                'path' => '/c/provision',
                'sort_order' => 36,
                'permission_view' => 'pos.provision.view',
            ],
        ]);

        foreach ($menuSeeds as $seed) {
            $portalId = $portalMap->get($seed['portal_code']);
            if (! $portalId) {
                continue;
            }

            $this->upsertCanonicalMenu($seed, (string) $portalId);
        }
    }

    private function upsertCanonicalMenu(array $seed, string $portalId): void
    {
        $canonicalCode = (string) $seed['code'];
        $codes = array_values(array_unique(array_filter(array_merge([$canonicalCode], $seed['legacy_codes'] ?? []))));

        DB::transaction(function () use ($seed, $portalId, $canonicalCode, $codes) {
            $menus = AccessMenu::query()->whereIn('code', $codes)->orderByRaw("case when code = ? then 0 else 1 end", [$canonicalCode])->get();
            $target = $menus->firstWhere('code', $canonicalCode) ?: $menus->first();

            $payload = [
                'portal_id' => $portalId,
                'code' => $canonicalCode,
                'name' => (string) $seed['name'],
                'path' => (string) $seed['path'],
                'sort_order' => (int) ($seed['sort_order'] ?? 0),
                'permission_view' => $seed['permission_view'] ?? null,
                'permission_create' => $seed['permission_create'] ?? null,
                'permission_update' => $seed['permission_update'] ?? null,
                'permission_delete' => $seed['permission_delete'] ?? null,
                'is_active' => true,
            ];

            if (!$target) {
                AccessMenu::query()->create($payload + ['id' => (string) Str::ulid()]);
                return;
            }

            $target->fill($payload);
            $target->save();
        });
    }
}
