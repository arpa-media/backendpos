<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as Policy;
use App\Models\User;
use App\Models\UserAccessAssignment;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ERP V8 I03 HF04: read-only Matrix -> desired direct Spatie permission names.
 * Mirrors I02 dry-run and V7 I05 Gate: exact-level overrides base, no fuzzy
 * role matching, active portal and menu required, view prerequisite to process.
 * Does NOT grant permission itself, modify task, or authorize a document.
 */
final class ErpV8I03Hf04ExecutivePermissionMatrix
{
    /** @return list<string> */
    public function desiredForAssignment(?UserAccessAssignment $assignment): array
    {
        return $this->inspect($assignment)['desired'];
    }

    /** @return array{status:string,identity:array,desired:array,checks:array} */
    public function inspect(?UserAccessAssignment $assignment): array
    {
        $report = ['status' => 'NO_ASSIGNMENT', 'identity' => [], 'desired' => [], 'checks' => []];
        if (!$assignment || !$assignment->user_id) return $report;

        $user = User::query()->find((string) $assignment->user_id);
        if (!$user) { $report['status'] = 'USER_MISSING'; return $report; }
        $identity = app(FundRequestV2V7I01MatrixIdentityResolver::class)->resolve($user);
        $report['identity'] = [
            'role' => (string) ($identity['role'] ?? ''),
            'level' => (string) ($identity['level'] ?? ''),
            'active' => (bool) ($identity['active'] ?? false),
        ];
        if (!($identity['active'] ?? false) || strtoupper((string) $identity['role']) !== 'EXECUTIVE'
            || (string) $identity['role_id'] !== (string) $assignment->access_role_id
            || (string) $identity['level_id'] !== (string) $assignment->access_level_id) {
            $report['status'] = 'NOT_ELIGIBLE_OR_ASSIGNMENT_MISMATCH'; return $report;
        }
        if ((bool) config('permission.teams', false)) {
            $report['status'] = 'SPATIE_TEAMS_UNSUPPORTED'; return $report;
        }
        // ERP-PD-FIX-V1-I08: Sanctum may be the authentication default.
        // The canonical Spatie business-permission namespace remains `web`.
        // Requiring AUTH_GUARD=web here discarded otherwise valid Executive
        // Matrix grants before the shared reconciler could persist them.
        if (!array_key_exists('web', (array) config('auth.guards', []))) {
            $report['status'] = 'SPATIE_WEB_GUARD_MISSING'; return $report;
        }
        foreach (['access_portals', 'access_menus', 'access_role_portal_permissions',
            'access_role_menu_permissions', 'permissions'] as $table) {
            if (!Schema::hasTable($table)) {
                $report['status'] = 'MISSING_TABLE_' . $table; return $report;
            }
        }
        $portalRows = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
            ->where('is_active', true)->limit(2)->get(['id']);
        if ($portalRows->count() !== 1) {
            $report['status'] = 'PORTAL_MISSING_OR_DUPLICATE'; return $report;
        }
        $portal = $portalRows->first();
        $portalGrant = $this->effective('access_role_portal_permissions', 'portal_id',
            (string) $portal->id, $identity, ['can_view']);
        if (!$portalGrant || !(bool) $portalGrant->can_view) {
            $report['status'] = 'PORTAL_MATRIX_DENIED'; return $report;
        }
        $report['status'] = 'OK';
        $desired = [];
        foreach (Catalog::chamberEntitlements() as $chamber => $entry) {
            if (!Policy::isExecutiveLevelForChamber((string) $identity['level'], $chamber)) continue;
            $menuRows = DB::table('access_menus')->where('portal_id', $portal->id)
                ->where('code', $entry['approval_menu'])->where('is_active', true)
                ->limit(2)->get(['id', 'permission_view', 'permission_update']);
            if ($menuRows->count() !== 1) {
                $report['checks'][$chamber] = 'MENU_MISSING_OR_DUPLICATE'; continue;
            }
            $menu = $menuRows->first();
            if ((string) $menu->permission_view !== $entry['approval_view']
                || (string) $menu->permission_update !== $entry['approval_process']) {
                $report['checks'][$chamber] = 'MENU_PERMISSION_MISMATCH'; continue;
            }
            $menuGrant = $this->effective('access_role_menu_permissions', 'menu_id',
                (string) $menu->id, $identity, ['can_view', 'can_edit']);
            if (!$menuGrant || !(bool) $menuGrant->can_view) {
                $report['checks'][$chamber] = 'MENU_MATRIX_VIEW_DENIED'; continue;
            }
            $candidates = [$entry['approval_view']];
            if ((bool) $menuGrant->can_edit) $candidates[] = $entry['approval_process'];
            $validPermissions = DB::table('permissions')->where('guard_name', 'web')
                ->whereIn('name', $candidates)->pluck('name')->all();
            $missing = array_values(array_diff($candidates, $validPermissions));
            if ($missing !== []) {
                $report['checks'][$chamber] = 'MISSING_SPATIE_CATALOG:'.implode(',', $missing);
                // Do not ever generate a process grant without a valid view permission.
                continue;
            }
            $desired = array_merge($desired, $candidates);
            $report['checks'][$chamber] = count($candidates) === 2 ? 'VIEW_PROCESS' : 'VIEW_ONLY';
        }
        $report['desired'] = array_values(array_unique($desired));
        return $report;
    }

    /** @param array{role_id:string,level_id:string} $identity */
    private function effective(string $table, string $column, string $id, array $identity, array $fields): ?object
    {
        $rows = DB::table($table)->where('access_role_id', $identity['role_id'])
            ->where($column, $id)
            ->where(static fn ($q) => $q->whereNull('access_level_id')
                ->orWhere('access_level_id', $identity['level_id']))
            ->get(array_merge(['access_level_id'], $fields));
        $exact = $rows->filter(static fn ($r): bool =>
            (string) ($r->access_level_id ?? '') === (string) $identity['level_id'])->values();
        if ($exact->count() > 1) return null;
        if ($exact->count() === 1) return $exact->first();
        $base = $rows->filter(static fn ($r): bool => $r->access_level_id === null)->values();
        return $base->count() === 1 ? $base->first() : null;
    }
}
