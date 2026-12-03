<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V6I04CrossChamberScopePolicy as Policy;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\Backoffice\V17NavigationContextResolver;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Support\Collection;

/** I04 PT scope; does not read/write grants or use browser-requested PT. */
final class FundRequestV2V6I04CrossChamberScopeService
{
    public function __construct(
        private readonly V17NavigationContextResolver $navigation,
        private readonly FundRequestV2V6I01ExecutiveScopeService $identity,
    ) {}

    /** @return Collection<int,object{company_code:string,chamber_code:string}> */
    public function pairs(User $actor): Collection
    {
        if (!(bool) $actor->is_active) return collect();
        $identity = $this->identity->identity($actor);
        if ($identity['role'] !== 'EXECUTIVE') return collect();
        $assigned = $this->navigation->resolveAssignedCompanyScope($actor);
        $items = collect();
        foreach (['BKJB', 'MDMF', 'APB'] as $company) {
            foreach (array_keys(Catalog::CHAMBERS) as $chamber) {
                if (Policy::permits($identity, $assigned, $company, $chamber)) {
                    $items->push((object) ['company_code' => $company, 'chamber_code' => $chamber]);
                }
            }
        }
        return $items;
    }

    public function allowsDocument(User $actor, FundRequestV2 $request): bool
    {
        return (bool) $actor->is_active && Policy::permits(
            $this->identity->identity($actor),
            $this->navigation->resolveAssignedCompanyScope($actor),
            (string) $request->company_code,
            (string) $request->source_chamber,
            (string) $request->scope_type,
            $request->outlet_id === null ? null : (string) $request->outlet_id,
        );
    }
}
