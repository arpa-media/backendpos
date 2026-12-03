<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;

/**
 * ERP V6 I04: pure PT/outlet scope predicate for opt-in central Executive.
 * NOT an Access Matrix grant: the Matrix + Spatie view/process intersection
 * must be checked in the service that authorizes the actual document.
 */
final class FundRequestV2V6I04CrossChamberScopePolicy
{
    /**
     * @param array{role:string,level:string} $identity
     * @param array<string,mixed> $assignedScope Never use admin-expanded navigation scope.
     */
    public static function permits(
        array $identity,
        array $assignedScope,
        string $company,
        string $chamber,
        string $scopeType = 'COMPANY',
        ?string $outletId = null,
    ): bool {
        $company = strtoupper(trim($company));
        $chamber = strtoupper(trim($chamber));
        if (strtoupper(trim((string) ($identity['role'] ?? ''))) !== 'EXECUTIVE'
            || !isset(Catalog::CHAMBERS[$chamber])
            || !in_array($company, ['BKJB', 'MDMF', 'APB'], true)
            || ($chamber === 'WAREHOUSE' && $company !== 'APB')) return false;

        $companies = array_map('strtoupper', array_map('strval', (array) ($assignedScope['company_codes'] ?? [])));
        if (!in_array($company, $companies, true)) return false;
        if ($scopeType === 'COMPANY') return $outletId === null;
        if ($scopeType !== 'OUTLET' || $chamber !== 'OPERASIONAL' || !$outletId) return false;
        $outlets = array_map('strval', (array) (($assignedScope['outlet_ids_by_company'] ?? [])[$company] ?? []));
        return in_array($outletId, $outlets, true);
    }
}
