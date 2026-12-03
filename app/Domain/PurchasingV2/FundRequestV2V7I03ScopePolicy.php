<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as ExecutivePolicy;

/**
 * ERP V7 I03: pure document data-scope predicate. NO V17 approval assignment,
 * nomination or membership; NO role-based bypass other than exact ADMIN/DEFAULT.
 * This is NOT a Matrix or Spatie permission, nor an approval task authorization.
 * Input scope must originate from a server-side HR/outlet assignment resolver.
 */
final class FundRequestV2V7I03ScopePolicy
{
    private const COMPANIES = ['BKJB', 'MDMF', 'APB'];

    /**
     * @param array{role:string,level:string,active:bool} $identity
     * @param array{company_codes?:array,outlet_ids_by_company?:array} $scope
     */
    public static function permits(
        array $identity,
        array $scope,
        string $company,
        string $chamber,
        string $scopeType = 'COMPANY',
        ?string $outletId = null,
    ): bool {
        $company = strtoupper(trim($company));
        if (empty($identity['active']) || !in_array($company, self::COMPANIES, true)
            || ($chamber === 'WAREHOUSE' && $company !== 'APB')
            || !in_array($chamber, array_keys(ExecutivePolicy::CHAMBER_LEVEL), true)
                && $chamber !== 'EXECUTIVE') return false;

        $companies = array_map('strtoupper', array_map('strval', (array) ($scope['company_codes'] ?? [])));
        if (!in_array($company, $companies, true)) return false;
        if ($scopeType === 'COMPANY') return $outletId === null;
        if ($scopeType !== 'OUTLET' || $chamber !== 'OPERASIONAL' || !$outletId) return false;
        $allowed = array_map('strval', (array) (($scope['outlet_ids_by_company'] ?? [])[$company] ?? []));
        return in_array((string) $outletId, $allowed, true);
    }

    /** @param array{role:string,level:string,active:bool} $identity */
    public static function executiveForChamber(array $identity, string $chamber): bool
    {
        return !empty($identity['active'])
            && strtoupper(trim((string) ($identity['role'] ?? ''))) === 'EXECUTIVE'
            && ExecutivePolicy::isExecutiveLevelForChamber((string) ($identity['level'] ?? ''), $chamber);
    }

    /** @param array{role:string,level:string,active:bool} $identity */
    public static function administrator(array $identity): bool
    {
        return !empty($identity['active'])
            && strtoupper(trim((string) ($identity['role'] ?? ''))) === 'ADMIN'
            && strtoupper(trim((string) ($identity['level'] ?? ''))) === 'DEFAULT';
    }
}
