<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as LevelPolicy;
use App\Models\UserAccessAssignment;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ERP V8 I03 HF03: Matrix-derived approval permissions that survive the
 * canonical UserManagementService::syncUserPermissions() replacement path.
 *
 * IMPORTANT: returns only the two canonical V7 approval permissions when the
 * effective, active Access Matrix has explicitly granted them. This does not
 * add PT scope, authorize documents, or bypass the V7 I05 gate (which checks
 * PT, current Spatie, request owner, and the pending task again at read time).
 * Never use actor->can() to compute desired grants: it would prevent a missing
 * Spatie permission from ever being restored by the sync that owns that grant.
 */
final class ErpV8I03Hf03ExecutiveMatrixPermissionService
{
    /** @return list<string> */
    public function forAssignment(?UserAccessAssignment $assignment): array
    {
        if ($assignment === null) return [];
        $assignment->loadMissing(['role', 'level']);
        $role = $assignment->role;
        $level = $assignment->level;
        if (!$role || !$level || !(bool) $role->is_active || !(bool) $level->is_active
            || strtoupper(trim((string) $role->code)) !== 'EXECUTIVE') return [];
        $roleId = (string) $assignment->access_role_id;
        $levelId = (string) $assignment->access_level_id;
        if ($roleId === '' || $levelId === '') return [];
        $levelCode = (string) $level->code;
        $eligible = [];
        foreach (Catalog::chamberEntitlements() as $chamber => $entry) {
            if (LevelPolicy::isExecutiveLevelForChamber($levelCode, $chamber)) {
                $eligible[] = $entry;
            }
        }
        if ($eligible === []) return [];
        foreach (['access_portals', 'access_menus', 'access_role_portal_permissions',
            'access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) return [];
        }
        $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
            ->where('is_active', true)->first(['id']);
        if (!$portal) return [];
        $portalGrant = $this->effectiveRow('access_role_portal_permissions', 'portal_id',
            (string) $portal->id, $roleId, $levelId, ['can_view']);
        if (!$portalGrant || !(bool) $portalGrant->can_view) return [];

        $desired = [];
        foreach ($eligible as $entry) {
            $menu = DB::table('access_menus')->where('portal_id', $portal->id)
                ->where('code', $entry['approval_menu'])->where('is_active', true)
                ->first(['id', 'permission_view', 'permission_update']);
            if (!$menu || (string) $menu->permission_view !== $entry['approval_view']
                || (string) $menu->permission_update !== $entry['approval_process']) continue;
            $grant = $this->effectiveRow('access_role_menu_permissions', 'menu_id',
                (string) $menu->id, $roleId, $levelId, ['can_view', 'can_edit']);
            if (!$grant || !(bool) $grant->can_view) continue;
            $desired[] = $entry['approval_view'];
            if ((bool) $grant->can_edit) $desired[] = $entry['approval_process'];
        }
        return array_values(array_unique($desired));
    }

    /** Exact-level overrides role default, duplicated rows fail closed. */
    private function effectiveRow(string $table, string $resourceColumn, string $resource,
        string $roleId, string $levelId, array $fields): ?object
    {
        $rows = DB::table($table)->where('access_role_id', $roleId)
            ->where($resourceColumn, $resource)
            ->where(static fn ($q) => $q->whereNull('access_level_id')
                ->orWhere('access_level_id', $levelId))
            ->get(array_merge(['access_level_id'], $fields));
        $specific = $rows->filter(static fn ($r): bool =>
            (string) ($r->access_level_id ?? '') === $levelId)->values();
        if ($specific->count() > 1) return null;
        if ($specific->count() === 1) return $specific->first();
        $default = $rows->filter(static fn ($r): bool => $r->access_level_id === null)->values();
        return $default->count() === 1 ? $default->first() : null;
    }
}
