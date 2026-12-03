<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as Policy;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ERP V7 I01 — NEW, non-wired Executive candidate gate.
 *
 * It checks current role/level, live Access Matrix portal + menu rows and
 * Spatie, using the EXISTING Executive approval card for Executive and Admin.
 * This is NOT a replacement for transactional per-document authorization:
 * later iterations integrate PT/outlet integrity, task locks, state/SoD and
 * handoff, then switch queues and endpoints together.
 *
 * Intentionally does not read ANY v17_* table.
 */
final class FundRequestV2V7I01ApprovalAccessService
{
    public function __construct(
        private readonly FundRequestV2V7I01MatrixIdentityResolver $identities,
    ) {}

    /** @return array{can_view:bool,can_process:bool} */
    public function capabilities(User $actor, FundRequestV2 $request): array
    {
        $deny = ['can_view' => false, 'can_process' => false];
        if (!$this->validRequestShape($request)) return $deny;
        $identity = $this->identities->resolve($actor);
        if (!$identity['active']) return $deny;
        if (!in_array(strtoupper((string) $identity['role']), ['EXECUTIVE', 'ADMIN'], true)) return $deny;
        if (strtoupper((string) $identity['role']) === 'ADMIN'
            && strtoupper((string) $identity['level']) !== 'DEFAULT') return $deny;
        if (strtoupper((string) $identity['role']) === 'EXECUTIVE'
            && !Policy::isExecutiveLevelForChamber((string) $identity['level'], (string) $request->source_chamber)) {
            return $deny;
        }

        $evidence = $this->currentGrantEvidence($actor, $identity);
        $roleLevel = ['role' => $identity['role'], 'level' => $identity['level'], 'active' => true];
        $source = (string) $request->source_chamber;
        $actorId = (string) $actor->getKey();
        $ownerId = (string) $request->requester_user_id;
        return [
            'can_view' => Policy::permits($roleLevel, $source, $evidence),
            'can_process' => Policy::permits($roleLevel, $source, $evidence, true, $actorId, $ownerId),
        ];
    }

    /** Only establishes candidacy. Always run existing task/document guards too. */
    public function assertEligibleForExecutiveDecision(User $actor, FundRequestV2 $request): void
    {
        if (!$this->capabilities($actor, $request)['can_process']) {
            throw new AuthorizationException('Akses Executive PRv2 tidak diberikan untuk chamber atau level ini.');
        }
    }

    /** @return array{matrix_view:bool,matrix_process:bool,spatie_view:bool,spatie_process:bool} */
    private function currentGrantEvidence(User $actor, array $identity): array
    {
        $deny = ['matrix_view' => false, 'matrix_process' => false, 'spatie_view' => false, 'spatie_process' => false];
        foreach (['access_portals', 'access_menus', 'access_role_portal_permissions', 'access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) return $deny;
        }
        $portal = DB::table('access_portals')
            ->where('code', Catalog::PORTAL_CODE)->where('is_active', true)->first(['id']);
        if (!$portal) return $deny;
        // Both ADMIN and EXECUTIVE use the existing Executive card; NEVER an
        // implicit admin privilege or the old dedicated Admin Override card.
        $menuCode = 'pur-v2-approval-executive';
        $viewPermission = 'purchasing_v2.approval.executive.view';
        $processPermission = 'purchasing_v2.approval.executive.process';
        $menu = DB::table('access_menus')
            ->where('portal_id', $portal->id)->where('code', $menuCode)
            ->where('is_active', true)
            ->first(['id', 'permission_view', 'permission_update']);
        if (!$menu || (string) $menu->permission_view !== $viewPermission
            || (string) $menu->permission_update !== $processPermission) return $deny;

        $roleId = (string) $identity['role_id'];
        $levelId = (string) $identity['level_id'];
        $portalRow = $this->effectiveRow('access_role_portal_permissions', 'portal_id',
            (string) $portal->id, $roleId, $levelId, ['can_view']);
        if (!$portalRow || !(bool) $portalRow->can_view) return $deny;
        $menuRow = $this->effectiveRow('access_role_menu_permissions', 'menu_id',
            (string) $menu->id, $roleId, $levelId, ['can_view', 'can_edit']);
        if (!$menuRow) return $deny;

        return [
            'matrix_view' => (bool) $menuRow->can_view,
            'matrix_process' => (bool) $menuRow->can_edit && (bool) $menuRow->can_view,
            'spatie_view' => (bool) $actor->can($viewPermission),
            'spatie_process' => (bool) $actor->can($processPermission),
        ];
    }

    /** Explicit level DENY must win over role-level default ALLOW. */
    private function effectiveRow(
        string $table,
        string $resourceColumn,
        string $resourceId,
        string $roleId,
        string $levelId,
        array $fields,
    ): ?object {
        $rows = DB::table($table)
            ->where('access_role_id', $roleId)->where($resourceColumn, $resourceId)
            ->where(static fn ($q) => $q->whereNull('access_level_id')->orWhere('access_level_id', $levelId))
            ->get(array_merge(['access_level_id'], $fields));
        $exact = $rows->first(static fn ($row): bool => (string) ($row->access_level_id ?? '') === $levelId);
        if ($exact) return $exact;
        return $rows->first(static fn ($row): bool => $row->access_level_id === null);
    }

    private function validRequestShape(FundRequestV2 $request): bool
    {
        $source = (string) $request->source_chamber;
        $company = (string) $request->company_code;
        $scope = (string) $request->scope_type;
        return Policy::expectedExecutiveLevel($source) !== null
            && in_array($company, ['BKJB', 'MDMF', 'APB'], true)
            && ($source !== 'WAREHOUSE' || $company === 'APB')
            && (string) $request->approval_chamber === $source
            && in_array($scope, ['COMPANY', 'OUTLET'], true)
            && ($scope === 'COMPANY' ? $request->outlet_id === null
                : ($source === 'OPERASIONAL' && $request->outlet_id !== null));
    }
}
