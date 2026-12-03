<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\FundRequestV2;
use LogicException;

/** I02 is permanently deny-by-default unless I03 explicitly wires a gate. */
final class DenyAllTransitionAuthorizer implements TransitionAuthorizer
{
    public function authorize(FundRequestV2 $request, string $action, string $actorUserId): void
    {
        throw new LogicException('Otorisasi alur pengajuan dana belum tersedia.');
    }
}
