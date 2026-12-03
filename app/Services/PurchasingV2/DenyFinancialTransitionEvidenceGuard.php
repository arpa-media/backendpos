<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\FundRequestV2;
use LogicException;

final class DenyFinancialTransitionEvidenceGuard implements TransitionEvidenceGuard
{
    public function assertSatisfied(FundRequestV2 $request, string $action, array $metadata): void
    {
        throw new LogicException('Financial evidence adapter not installed: PO, transfer and GL actions disabled.');
    }
}
