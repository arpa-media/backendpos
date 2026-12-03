<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as Policy;
use App\Domain\PurchasingV2\FundRequestV2V7I03ScopePolicy as ScopePolicy;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
// ERP V7 I03: V17 navigation import retired from this PRv2 service.
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ERP V6 I01: ONE server-only scope source shared by the Executive candidate
 * scanner, record read and approval decision. This is NEVER a permission grant.
 * Access Matrix + Spatie checks remain in V5 candidate gate/MatrixAccessService.
 */
final class FundRequestV2V6I01ExecutiveScopeService
{
    public function __construct(private readonly FundRequestV2V7I03DataScopeService $scope) {}

    /** @return array{role:string,level:string} */
    public function identity(User $actor): array
    {
        $identity = $this->scope->identity($actor);
        return ['role' => $identity['role'], 'level' => $identity['level']];
    }

    /** @return Collection<int,object{company_code:string,chamber_code:string}> */
    public function pairs(User $actor): Collection
    {
        if (!(bool) $actor->is_active) return collect();
        $identity = $this->scope->identity($actor);
        if ($identity['role'] !== 'EXECUTIVE' || $identity['level'] === '') return collect();
        $assigned = $this->scope->scopeForActor($actor);
        $pairs = collect();
        foreach (['BKJB', 'MDMF', 'APB'] as $company) {
            foreach (array_keys(Policy::CHAMBER_LEVEL) as $chamber) {
                if (!ScopePolicy::executiveForChamber($identity, $chamber)
                    || !ScopePolicy::permits($identity, $assigned, $company, $chamber)) continue;
                $pairs->push((object) ['company_code' => $company, 'chamber_code' => $chamber]);
            }
        }
        return $pairs;
    }

    public function allowsDocument(User $actor, FundRequestV2 $request): bool
    {
        $identity = $this->scope->identity($actor);
        return ScopePolicy::executiveForChamber($identity, (string) $request->source_chamber)
            && $this->scope->permits($actor, $request);
    }
}
