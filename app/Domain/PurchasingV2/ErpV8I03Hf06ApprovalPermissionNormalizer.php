<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;

/**
 * ERP V8 I03 HF06: single deterministic source for scoped approval Spatie grants.
 *
 * Access Matrix is the input; Matrix+role/level policy is the effective grant.
 * Only ADMIN/DEFAULT retains explicit scoped approval grants from its Matrix
 * snapshot (its document authorization is still checked separately by V7 Gate).
 * Any other identity receives only its explicitly allowed Executive chamber(s).
 * All unrelated permissions are preserved without change.
 *
 * Pure helper; does not write DB or authorize an approval decision.
 */
final class ErpV8I03Hf06ApprovalPermissionNormalizer
{
    private const PREFIX = 'purchasing_v2.approval.chamber.';

    /** @param list<string> $snapshotNames
     *  @param list<string> $matrixDerivedCanonical Names resolved by the HF04 Matrix service, BEFORE menu traversal
     *  @return list<string>
     */
    public static function reconcile(array $snapshotNames, array $matrixDerivedCanonical, string $role, string $level): array
    {
        $role = strtoupper(trim($role));
        $level = strtoupper(trim($level));
        $result = [];
        foreach ($snapshotNames as $value) {
            $name = trim((string) $value);
            if ($name === '') continue;
            if ($role === 'ADMIN' && $level === 'DEFAULT') {
                $result[] = $name; // Admin still needs explicit menu Matrix grant and V7 Gate checks.
                continue;
            }
            if (!str_starts_with($name, self::PREFIX)) $result[] = $name;
        }

        if ($role === 'EXECUTIVE') {
            $desired = array_fill_keys($matrixDerivedCanonical, true);
            foreach (Catalog::chamberEntitlements() as $chamber => $entry) {
                if (!FundRequestV2V7I01ApprovalPolicy::isExecutiveLevelForChamber($level, $chamber)) continue;
                $view = (string) $entry['approval_view'];
                $process = (string) $entry['approval_process'];
                if (isset($desired[$view])) {
                    $result[] = $view;
                    // Enforce view prerequisite for process even if input was malformed.
                    if (isset($desired[$process])) $result[] = $process;
                }
            }
        }
        return array_values(array_unique($result));
    }
}
