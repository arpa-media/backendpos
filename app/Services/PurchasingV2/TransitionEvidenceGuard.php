<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\FundRequestV2;

/** I08–I14 must verify actual PO, transfer, approval, GR or posting receipts. */
interface TransitionEvidenceGuard
{
    public function assertSatisfied(FundRequestV2 $request, string $action, array $metadata): void;
}
