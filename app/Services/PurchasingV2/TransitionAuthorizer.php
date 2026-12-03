<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\FundRequestV2;

/** Integration point for I03's server-resolved Spatie + chamber/PT/outlet gate. */
interface TransitionAuthorizer
{
    public function authorize(FundRequestV2 $request, string $action, string $actorUserId): void;
}
