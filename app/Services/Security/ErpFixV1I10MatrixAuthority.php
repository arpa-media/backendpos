<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\User;
use App\Models\UserAccessAssignment;
use App\Services\Purchasing\PurchasingDocumentScopeService;
use App\Services\UserManagementService;

/**
 * ERP-FIX-V1-I10: READ-ONLY Matrix authority for legacy ERP endpoints.
 *
 * No seed identity, NISJ, username, Spatie role name, or login token grants
 * business rights. Spatie web permissions are a required materialization of
 * the Matrix, not an additional source of authority. No repair writes here.
 */
final class ErpFixV1I10MatrixAuthority
{
    private function activeAssignment(User $user): ?UserAccessAssignment
    {
        if (! (bool) $user->is_active) {
            return null;
        }

        $matches = UserAccessAssignment::query()
            ->with(['role', 'level'])
            ->where('user_id', $user->getKey())
            ->limit(2)->get();

        if ($matches->count() !== 1) {
            return null;
        }

        $assignment = $matches->first();
        if (! $assignment || ! (bool) ($assignment->role?->is_active ?? false)
            || ($assignment->access_level_id !== null && ! (bool) ($assignment->level?->is_active ?? false))) {
            return null;
        }

        return $assignment;
    }

    public function hasIdentity(User $user, string $role, string $level): bool
    {
        $assignment = $this->activeAssignment($user);

        return $assignment !== null
            && strtoupper(trim((string) ($assignment->role?->code ?? ''))) === strtoupper($role)
            && strtoupper(trim((string) ($assignment->level?->code ?? ''))) === strtoupper($level);
    }

    public function hasRoleCode(User $user, string $role): bool
    {
        $assignment = $this->activeAssignment($user);
        return $assignment !== null
            && strtoupper(trim((string) ($assignment->role?->code ?? ''))) === strtoupper($role);
    }

    public function isAdministrator(User $user): bool
    {
        return $this->hasIdentity($user, 'ADMIN', 'DEFAULT');
    }

    public function hasMatrixPermission(User $user, string $permission): bool
    {
        if ($permission === '' || $this->activeAssignment($user) === null) {
            return false;
        }

        // I09 read-only projection: no ensureAssignment(), catalog seed, pivot sync.
        $desired = app(UserManagementService::class)->matrixPermissionNamesForUser($user);
        if (! in_array($permission, $desired, true)) {
            return false;
        }

        // Canonical business permission guard is web even when Sanctum issues
        // the bearer token or a legacy Spatie role is attached under sanctum.
        return $user->getAllPermissions()->contains(static function ($row) use ($permission): bool {
            return (string) $row->name === $permission && (string) $row->guard_name === 'web';
        });
    }

    /**
     * Choose warehouse scope only when the administrator has a visible Matrix
     * Warehouse menu and its web permission. Role alone cannot expand scope.
     */
    public function canAdjustWarehouseScope(User $user): bool
    {
        if (! $this->isAdministrator($user)) {
            return false;
        }

        $access = app(UserManagementService::class)->buildSessionAccess($user, null, true);
        foreach ($access['menus'] ?? [] as $menu) {
            if (! str_starts_with(strtolower((string) ($menu['code'] ?? '')), 'warehouse-')
                || ! (bool) ($menu['can_view'] ?? false)) {
                continue;
            }
            $permission = (string) ($menu['permission_view'] ?? '');
            if ($this->hasMatrixPermission($user, $permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Non-admin approval must stay inside the actor's mapped PT/outlet.
     * Ambiguous legacy documents/mappings fail closed for cross-outlet actions.
     * ADMIN/DEFAULT still needs the separate Matrix action permission.
     */
    public function hasDocumentScope(
        User $user,
        ?string $companyCode,
        ?string $documentOutletId,
        ?string $businessDate = null,
    ): bool {
        if ($this->isAdministrator($user)) {
            return true;
        }

        $user->loadMissing('employee.assignment');
        $actorOutlet = (string) ($user->employee?->assignment?->outlet_id ?: $user->outlet_id ?: '');
        if ($actorOutlet === '') {
            return false;
        }

        $date = $businessDate ?: now('Asia/Jakarta')->toDateString();
        $scope = app(PurchasingDocumentScopeService::class);
        $actorCompany = strtoupper((string) $scope->companyForOutletOrNull($actorOutlet, $date));
        $targetCompany = strtoupper(trim((string) $companyCode));
        if ($targetCompany === '' && $documentOutletId) {
            $targetCompany = strtoupper((string) $scope->companyForOutletOrNull($documentOutletId, $date));
        }

        return $actorCompany !== '' && $targetCompany !== '' && $actorCompany === $targetCompany;
    }
}
