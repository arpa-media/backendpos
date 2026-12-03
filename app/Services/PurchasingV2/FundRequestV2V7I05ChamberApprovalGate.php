<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as LevelPolicy;
use App\Domain\PurchasingV2\FundRequestV2V7I03ScopePolicy as ScopePolicy;
use App\Domain\PurchasingV2\FundRequestV2V7I05ChamberDecisionPolicy as DecisionPolicy;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V7 I05 server-side Executive/ADMIN gate for BOTH PENGAJUAN and REIMBURSE.
 * Source of truth: active access assignment + PT/outlet scope + precise I02
 * per-chamber Matrix View/Edit row + current Spatie permissions.
 * No implicit ADMIN bypass; an explicit level row DENY wins over role default.
 * Do not cache live grants outside an individual call (revocation-safe).
 */
final class FundRequestV2V7I05ChamberApprovalGate
{
    public function __construct(
        private readonly FundRequestV2V7I01MatrixIdentityResolver $identities,
        private readonly FundRequestV2V7I03DataScopeService $scope,
    ) {}

    /** @return array{can_view:bool,can_process:bool,authority:?string} */
    public function capabilities(User $actor, FundRequestV2 $document): array
    {
        $deny = self::deny();
        if (!$actor->is_active || !in_array((string) $document->mode, ['PENGAJUAN', 'REIMBURSE'], true)
            || !in_array((string) $document->company_code, ['BKJB', 'MDMF', 'APB'], true)
            || (string) $document->approval_chamber !== (string) $document->source_chamber
            || LevelPolicy::expectedExecutiveLevel((string) $document->source_chamber) === null) return $deny;
        $identity = $this->identities->resolve($actor);
        if (!$this->roleLevelMatches($identity, (string) $document->source_chamber)) return $deny;
        // ERP V11 I02: the active ADMIN/DEFAULT identity can review all mapped PTs;
        // non-admins retain exact HR-derived PT/outlet scope. This is NOT a grant:
        // live per-chamber Matrix + Spatie are required immediately below, and
        // MatrixAccessService validates company/outlet integrity on every read.
        $admin = ErpV11I02AdminPolicy::isAdmin($identity);
        if (!$admin && !$this->scope->permits($actor, $document)) return $deny;
        return DecisionPolicy::capabilities(
            $identity, (string) $document->source_chamber,
            $this->grantEvidence($actor, $identity, (string) $document->source_chamber),
            (string) $actor->getKey(), (string) $document->requester_user_id,
        );
    }

    public function assertView(User $actor, FundRequestV2 $document): void
    {
        if (!$this->capabilities($actor, $document)['can_view']) {
            throw new AuthorizationException('Persetujuan Executive chamber ini tidak dapat dibaca.');
        }
    }

    public function assertProcess(User $actor, FundRequestV2 $document): void
    {
        if (!$this->capabilities($actor, $document)['can_process']) {
            throw new AuthorizationException('Process Executive ditolak: periksa Matrix, task, level dan kebijakan self-approval.');
        }
    }

    public function authority(User $actor, FundRequestV2 $document): string
    {
        $result = $this->capabilities($actor, $document);
        if (!$result['can_process'] || $result['authority'] === null) {
            throw new AuthorizationException('Keputusan Executive tidak terotorisasi.');
        }
        return $result['authority'];
    }

    /**
     * Read-only coarse candidates. Final document checks remain mandatory.
     * Used by the existing Executive queue and source-chamber monitor. Both
     * ADMIN and EXECUTIVE are filtered to explicitly granted chamber/PT pairs.
     * @return Collection<int,object{company_code:string,chamber_code:string}>
     */
    public function candidatePairs(User $actor, bool $requireProcess = false): Collection
    {
        $result = collect();
        $identity = $this->identities->resolve($actor);
        if (!$identity['active']) return $result;
        // Only ADMIN/DEFAULT may enumerate all active-company candidates; the
        // chamber's Matrix View/Edit and Spatie permission still gate each pair.
        $scope = ErpV11I02AdminPolicy::isAdmin($identity)
            ? ['company_codes' => ['BKJB', 'MDMF', 'APB'], 'outlet_ids_by_company' => []]
            : $this->scope->scopeForActor($actor);
        foreach (array_keys(Catalog::chamberEntitlements()) as $chamber) {
            if (!$this->roleLevelMatches($identity, $chamber)) continue;
            $evidence = $this->grantEvidence($actor, $identity, $chamber);
            $view = LevelPolicy::permits($identity, $chamber, $evidence);
            if (!$view || ($requireProcess
                && (!$evidence['matrix_process'] || !$evidence['spatie_process']))) continue;
            foreach (['BKJB', 'MDMF', 'APB'] as $company) {
                if (ScopePolicy::permits($identity, $scope, $company, $chamber, 'COMPANY')) {
                    $result->push((object) ['company_code' => $company, 'chamber_code' => $chamber]);
                }
            }
        }
        return $result;
    }

    /**
     * @param array{role:string,level:string,active:bool,role_id:?string,level_id:?string} $identity
     */
    private function roleLevelMatches(array $identity, string $chamber): bool
    {
        if (!$identity['active']) return false;
        $role = strtoupper(trim((string) $identity['role']));
        return ($role === 'EXECUTIVE' && LevelPolicy::isExecutiveLevelForChamber((string) $identity['level'], $chamber))
            || ($role === 'ADMIN' && strtoupper(trim((string) $identity['level'])) === 'DEFAULT');
    }

    /**
     * @param array{role:string,level:string,active:bool,role_id:?string,level_id:?string} $identity
     * @return array{matrix_view:bool,matrix_process:bool,spatie_view:bool,spatie_process:bool}
     */
    private function grantEvidence(User $actor, array $identity, string $chamber): array
    {
        $deny = ['matrix_view' => false, 'matrix_process' => false,
            'spatie_view' => false, 'spatie_process' => false];
        foreach (['access_portals', 'access_menus', 'access_role_portal_permissions',
            'access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) return $deny;
        }
        $entry = Catalog::chamberEntitlements()[$chamber] ?? null;
        if ($entry === null || !$identity['role_id'] || !$identity['level_id']) return $deny;
        $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
            ->where('is_active', true)->first(['id']);
        if (!$portal) return $deny;
        $menu = DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', $entry['approval_menu'])->where('is_active', true)
            ->first(['id', 'permission_view', 'permission_update']);
        if (!$menu || (string) $menu->permission_view !== $entry['approval_view']
            || (string) $menu->permission_update !== $entry['approval_process']) return $deny;
        $portalGrant = $this->effectiveRow('access_role_portal_permissions', 'portal_id',
            (string) $portal->id, $identity, ['can_view']);
        if (!$portalGrant || !(bool) $portalGrant->can_view) return $deny;
        $menuGrant = $this->effectiveRow('access_role_menu_permissions', 'menu_id',
            (string) $menu->id, $identity, ['can_view', 'can_edit']);
        if (!$menuGrant) return $deny;
        $view = (bool) $menuGrant->can_view;
        return [
            'matrix_view' => $view,
            'matrix_process' => $view && (bool) $menuGrant->can_edit,
            'spatie_view' => (bool) $actor->can($entry['approval_view']),
            'spatie_process' => (bool) $actor->can($entry['approval_process']),
        ];
    }

    /** Exact-level row wins; duplicated grants fail closed. */
    private function effectiveRow(string $table, string $column, string $resourceId,
        array $identity, array $fields): ?object
    {
        $rows = DB::table($table)
            ->where('access_role_id', $identity['role_id'])
            ->where($column, $resourceId)
            ->where(static fn ($q) => $q->whereNull('access_level_id')
                ->orWhere('access_level_id', $identity['level_id']))
            ->get(array_merge(['access_level_id'], $fields));
        $exact = $rows->filter(static fn ($row): bool =>
            (string) ($row->access_level_id ?? '') === (string) $identity['level_id'])->values();
        if ($exact->count() > 1) return null;
        if ($exact->count() === 1) return $exact->first();
        $default = $rows->filter(static fn ($row): bool => $row->access_level_id === null)->values();
        return $default->count() === 1 ? $default->first() : null;
    }

    private static function deny(): array
    {
        return ['can_view' => false, 'can_process' => false, 'authority' => null];
    }
}
