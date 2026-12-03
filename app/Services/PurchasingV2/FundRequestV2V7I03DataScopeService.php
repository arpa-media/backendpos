<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V7I03ScopePolicy as Policy;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\Backoffice\V17NavigationContextResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * V7 I03 scope adapter. Only uses the existing HR Squad/Employee -> Outlet/PT
 * assignment resolution path from NavigationContextResolver. It does NOT call
 * V17 membership, chamber nomination, Executive hierarchy, or Matrix tables
 * for the purpose of granting approval. Access Matrix + Spatie remain enforced
 * at the MatrixAccessService and launcher permission layer.
 *
 * The existing HR/PT resolver will be isolated further in I09. Keeping this
 * specific HR assignment method avoids guessing live database columns.
 */
final class FundRequestV2V7I03DataScopeService
{
    public function __construct(
        private readonly FundRequestV2V7I01MatrixIdentityResolver $identities,
        private readonly V17NavigationContextResolver $hrCompanyScope,
        private readonly FundRequestV2I02OperationalOutletCatalog $i02Outlets,
    ) {}

    /** @return array{role:string,level:string,active:bool} */
    public function identity(User $actor): array
    {
        $identity = $this->identities->resolve($actor);
        // A requester may intentionally have a role-wide (ALL levels) Matrix
        // assignment with NULL access_level_id. I01's Executive identity gate
        // correctly denies NULL levels, but non-privileged requesters must be
        // able to use explicit role-wide menu grants. Fail closed on duplicate,
        // inactive or corrupted assignments; NEVER allow privileged NULL level.
        if (!$identity['active'] && (bool) $actor->is_active) {
            $rows = DB::table('user_access_assignments as ua')
                ->join('access_roles as ar', 'ar.id', '=', 'ua.access_role_id')
                ->where('ua.user_id', $actor->getKey())
                ->limit(2)
                ->get(['ua.access_level_id', 'ar.code as role', 'ar.is_active as role_active']);
            if ($rows->count() === 1) {
                $candidate = $rows->first();
                $role = strtoupper(trim((string) ($candidate->role ?? '')));
                if ((bool) ($candidate->role_active ?? false)
                    && ($candidate->access_level_id ?? null) === null
                    && $role !== '' && !in_array($role, ['ADMIN', 'EXECUTIVE'], true)) {
                    $identity = array_merge($identity, ['role' => $role, 'level' => '', 'active' => true]);
                }
            }
        }
        return [
            'role' => strtoupper(trim((string) $identity['role'])),
            'level' => strtoupper(trim((string) $identity['level'])),
            'active' => (bool) $identity['active'],
        ];
    }

    public function isAdmin(User $actor): bool
    {
        return Policy::administrator($this->identity($actor));
    }

    /**
     * Returns Purchasing PT/outlet scope, never a menu or approval grant.
     * ADMIN/DEFAULT uses the already-existing mapped-outlet expansion.
     * An unrelated/stale Spatie admin role does not trigger this expansion.
     * @return array{company_codes:array,outlet_ids_by_company:array,source:string,unresolved:array}
     */
    public function scopeForActor(User $actor): array
    {
        $none = ['company_codes' => [], 'outlet_ids_by_company' => [],
            'source' => 'v7-i03-deny', 'unresolved' => []];
        $identity = $this->identity($actor);
        if (!$identity['active']) return $none;
        // I02-HF01: BKJB/MDMF are a shared Purchasing V2 request domain.
        // Matrix/Spatie and chamber role-level still gate every menu/action.
        // APB membership stays HR-assigned and is only offered by Warehouse.
        $assigned = Policy::administrator($identity)
            ? $this->hrCompanyScope->resolveCompanyScope($actor)
            : $this->hrCompanyScope->resolveAssignedCompanyScope($actor);
        $assigned['company_codes'] = array_values(array_unique(array_merge(
            (array) ($assigned['company_codes'] ?? []), ['BKJB', 'MDMF']
        )));
        return $assigned;
    }

    public function permits(User $actor, FundRequestV2 $request): bool
    {
        return $this->permitsWithScope($this->identity($actor), $this->scopeForActor($actor), $request);
    }

    /** @param array{role:string,level:string,active:bool} $identity */
    public function permitsWithScope(array $identity, array $scope, FundRequestV2 $request): bool
    {
        // I02: PT stays HR/Matrix-authorized. Only OPERATIONAL/OUTLET may use
        // another active Finance-mapped type=outlet in that SAME PT. Historical
        // assigned IDs remain readable; no Executive/Finance grant is added.
        $company = strtoupper(trim((string) $request->company_code));
        $outletId = $request->outlet_id === null ? '' : (string) $request->outlet_id;
        if ((string) $request->source_chamber === 'OPERASIONAL'
            && (string) $request->scope_type === 'OUTLET'
            && !empty($identity['active'])
            && $outletId !== ''
            && in_array($company, (array) ($scope['company_codes'] ?? []), true)
            && !in_array($outletId, array_map('strval', (array) (($scope['outlet_ids_by_company'] ?? [])[$company] ?? [])), true)
            && $this->i02Outlets->contains($company, $outletId)) {
            $scope['outlet_ids_by_company'][$company][] = $outletId;
        }
        return Policy::permits($identity, $scope,
            (string) $request->company_code, (string) $request->source_chamber,
            (string) $request->scope_type,
            $request->outlet_id === null ? null : (string) $request->outlet_id);
    }

    public function assertWithin(User $actor, FundRequestV2 $request): void
    {
        if (!$this->permits($actor, $request)) {
            throw new AuthorizationException('PT/outlet PRv2 berada di luar penugasan akun.');
        }
    }

    /** Server-side context used by the existing state/action decision policy. */
    public function actorContext(User $actor, FundRequestV2 $request): array
    {
        $identity = $this->identity($actor);
        $scoped = $this->permitsWithScope($identity, $this->scopeForActor($actor), $request);
        $role = $identity['role'];
        $level = $identity['level'];
        $source = (string) $request->source_chamber;
        $admin = $scoped && Policy::administrator($identity);
        return [
            'id' => (string) $actor->getKey(),
            'active' => (bool) $identity['active'],
            'company_code' => (string) $request->company_code,
            'company_member' => $scoped,
            // Requester ownership is additionally checked by DecisionPolicy.
            'origin_chamber_member' => $scoped,
            'ga_chamber_member' => $scoped && in_array($role, ['GA', 'GENERAL_AFFAIR'], true),
            'is_assigned_executive' => $scoped && Policy::executiveForChamber($identity, $source),
            // Retired in V7: no cross-level authority through this old override.
            'is_cross_chamber_executive' => false,
            'is_finance_reviewer' => $scoped && $role === 'FINANCE' && $level === 'REVIEWER',
            'is_finance_approver' => $scoped && \App\Domain\PurchasingV2\FundRequestV2I20FinanceApproverContract::actor($role, $level), // ERP-PD-FIX-V1-I20
            'admin_default' => $admin,
        ];
    }
}
