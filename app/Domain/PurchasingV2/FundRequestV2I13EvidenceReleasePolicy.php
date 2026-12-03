<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

/**
 * ERP-FIX-PR-I13: explicit post-release states for private realization evidence.
 * A status alone never authorizes a download: a matching RELEASED disbursement
 * for the same request and company is also mandatory at read time.
 */
final class FundRequestV2I13EvidenceReleasePolicy
{
    public const POST_RELEASE_STATES = [
        'FUNDS_RELEASED',
        'REALIZATION_SUBMITTED',
        'REALIZATION_CORRECTION_REQUIRED',
        'SHORTFALL_APPROVAL',
        'SHORTFALL_RELEASED',
        'SURPLUS_RETURN_PENDING',
        'SURPLUS_RETURN_VERIFICATION',
        'TAX_DOCUMENTS_REQUIRED',
        'FINAL_REVIEW',
        'FINAL_APPROVAL',
        'GR_COMPLETED',
        'SETTLED',
        'PAID', // backward-compatible read only; not a new state transition.
    ];

    public static function hasReachedFundsReleased(string $status): bool
    {
        return in_array(strtoupper(trim($status)), self::POST_RELEASE_STATES, true);
    }
}
