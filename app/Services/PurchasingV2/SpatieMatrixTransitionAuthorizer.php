<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\FundRequestV2;

/**
 * I03 opt-in implementation of the I02 adapter interface.
 * Not bound to the I02 workflow by default. I05+ will inject explicitly,
 * and I14 will provide the financial EvidenceGuard.
 */
final class SpatieMatrixTransitionAuthorizer implements TransitionAuthorizer
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $access) {}

    public function authorize(FundRequestV2 $request, string $action, string $actorUserId): void
    {
        $this->access->authorize($request, $action, $actorUserId);
    }
}
