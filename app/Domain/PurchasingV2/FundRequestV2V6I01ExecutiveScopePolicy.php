<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use App\Services\PurchasingV2\FundRequestV2V4I01Hf01Scope;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;

/**
 * Pure, deny-by-default document scope predicate. No browser PT/chamber
 * inputs, Spatie labels, V17 executive nominations, or implicit wildcard.
 * Matrix+Spatie view/process grants are checked by the caller separately.
 */
final class FundRequestV2V6I01ExecutiveScopePolicy
{
    /**
     * @param array{role:string,level:string} $identity Active Access Matrix assignment
     * @param array<string,mixed> $assignedScope Server-resolved HR/outlet PT scope (not admin-expanded)
     */
    public static function permits(
        array $identity,
        array $assignedScope,
        string $company,
        string $origin,
        string $scopeType = 'COMPANY',
        ?string $outletId = null,
    ): bool {
        $company = strtoupper(trim($company));
        $origin = strtoupper(trim($origin));
        if (!isset(Catalog::CHAMBERS[$origin])
            || !in_array($company, ['BKJB', 'MDMF', 'APB'], true)
            || ($origin === 'WAREHOUSE' && $company !== 'APB')
            || !FundRequestV2V4I01Hf01Scope::matches(
                (string) ($identity['role'] ?? ''), (string) ($identity['level'] ?? ''), $origin
            )) {
            return false;
        }

        $companies = array_map('strtoupper', array_map('strval', (array) ($assignedScope['company_codes'] ?? [])));
        if (!in_array($company, $companies, true)) return false;
        if ($scopeType === 'COMPANY') return $outletId === null;
        if ($scopeType !== 'OUTLET' || $origin !== 'OPERASIONAL' || !$outletId) return false;

        // PT membership alone does not grant access to every outlet.
        $outlets = array_map('strval', (array) (($assignedScope['outlet_ids_by_company'] ?? [])[$company] ?? []));
        return in_array($outletId, $outlets, true);
    }
}
