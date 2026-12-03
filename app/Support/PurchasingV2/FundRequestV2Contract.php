<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

use InvalidArgumentException;

/**
 * ERP Purchasing V2 / I01: pure, side-effect-free requirements contract.
 *
 * IMPORTANT: This class DOES NOT authorize a user. Callers must derive the
 * active PT, allowed PT list, and authorized outlets from server-side access
 * services, never from a client-provided list. Feature is disabled in I01.
 */
final class FundRequestV2Contract
{
    public const VERSION = 'ERP_PURCHASING_V2_I01';

    public const MODES = ['PENGAJUAN', 'REIMBURSE'];

    public const CHAMBERS = [
        'OPERASIONAL',
        'HUMAN_RESOURCE',
        'FINANCE',
        'GENERAL_AFFAIR',
        'PURCHASING',
        'BRAND',
        'EXECUTIVE',
        'WAREHOUSE',
    ];

    public const CATEGORIES = [
        'PURCHASE' => ['label' => 'Purchase', 'requester_estimate_required' => true, 'ga_review_required' => false],
        'ASSET' => ['label' => 'Aset', 'requester_estimate_required' => false, 'ga_review_required' => true],
        'SERVICE' => ['label' => 'Service', 'requester_estimate_required' => false, 'ga_review_required' => true],
        'TRANSPORT_ACCOMMODATION' => ['label' => 'Transportasi/Akomodasi', 'requester_estimate_required' => true, 'ga_review_required' => false],
        'RESEARCH_TRAINING' => ['label' => 'RnD/Pelatihan', 'requester_estimate_required' => true, 'ga_review_required' => false],
    ];

    /** Planned V2 stages only; DO NOT write these to existing pur_fund_requests.status in I01. */
    public const STAGES = [
        'DRAFT', 'SUBMITTED', 'EXECUTIVE_APPROVED', 'GA_REVIEW',
        'FINANCE_REVIEW', 'FINANCE_APPROVAL', 'PO_ISSUED',
        'FUNDS_RELEASED', 'REALIZATION_SUBMITTED', 'SHORTFALL_APPROVAL',
        'SHORTFALL_RELEASED', 'SURPLUS_RETURN_PENDING',
        'SURPLUS_RETURN_VERIFICATION', 'TAX_DOCUMENTS_REQUIRED',
        'FINAL_REVIEW', 'FINAL_APPROVAL', 'GR_COMPLETED', 'SETTLED',
        'REJECTED_BY_EXECUTIVE', 'REJECTED_BY_REVIEWER',
        'REJECTED_BY_APPROVER', 'REVISION_REQUIRED',
    ];

    public static function canonicalChamber(string $value): string
    {
        $normalized = trim((string) preg_replace('/_+/', '_', (string) preg_replace('/[^A-Z0-9]+/', '_', strtoupper(trim($value)))), '_');
        $aliases = [
            'OPERATIONAL' => 'OPERASIONAL',
            'OPERATIONS' => 'OPERASIONAL',
            'HR' => 'HUMAN_RESOURCE',
            'HRD' => 'HUMAN_RESOURCE',
            'HUMAN_RESOURCES' => 'HUMAN_RESOURCE',
            'GA' => 'GENERAL_AFFAIR',
            'GENERAL_AFFAIRS' => 'GENERAL_AFFAIR',
            'PURCHASING_PROCUREMENT' => 'PURCHASING',
            'PURCHASING_AND_PROCUREMENT' => 'PURCHASING',
        ];
        $normalized = $aliases[$normalized] ?? $normalized;
        if (! in_array($normalized, self::CHAMBERS, true)) {
            throw new InvalidArgumentException('Unknown or unauthorized chamber context.');
        }
        return $normalized;
    }

    public static function category(string $code): array
    {
        $code = strtoupper(trim($code));
        if (! array_key_exists($code, self::CATEGORIES)) {
            throw new InvalidArgumentException('Invalid Fund Request V2 category.');
        }
        return self::CATEGORIES[$code];
    }

    /**
     * Preliminary scope contract for I04 server-side integration.
     * $authorizedCompanies and $authorizedOutlets MUST come from server DB access
     * resolver, not request body. Every selected company/outlet is revalidated.
     *
     * @param list<string> $authorizedCompanies
     * @param list<array{id: string, company_code: string}> $authorizedOutlets
     * @return array<string, mixed>
     */
    public static function resolveScope(
        string $originChamber,
        string $activeCompany,
        array $authorizedCompanies,
        string $requestedScope = 'COMPANY',
        ?string $selectedCompany = null,
        ?string $selectedOutletId = null,
        array $authorizedOutlets = [],
    ): array {
        $origin = self::canonicalChamber($originChamber);
        $activeCompany = strtoupper(trim($activeCompany));
        $companies = array_values(array_unique(array_filter(array_map(
            static fn ($code): string => strtoupper(trim((string) $code)), $authorizedCompanies,
        ))));
        if ($activeCompany === '' || ! in_array($activeCompany, $companies, true)) {
            throw new InvalidArgumentException('Active company has no server-authorized membership.');
        }

        $scope = strtoupper(trim($requestedScope));
        if (! in_array($scope, ['COMPANY', 'OUTLET'], true)) {
            throw new InvalidArgumentException('Unknown scope type.');
        }
        if ($origin !== 'OPERASIONAL' && $scope !== 'COMPANY') {
            throw new InvalidArgumentException('Only Operasional may choose Outlet scope.');
        }

        $company = strtoupper(trim($selectedCompany ?? $activeCompany));
        if ($origin !== 'OPERASIONAL' && $company !== $activeCompany) {
            throw new InvalidArgumentException('Company is locked for non-Operasional chamber.');
        }
        if (! in_array($company, $companies, true)) {
            throw new InvalidArgumentException('Selected company is not authorized.');
        }

        $outletId = $selectedOutletId !== null ? trim($selectedOutletId) : null;
        if ($scope === 'COMPANY' && $outletId !== null && $outletId !== '') {
            throw new InvalidArgumentException('Outlet ID is not permitted for COMPANY scope.');
        }
        if ($scope === 'OUTLET') {
            if ($outletId === null || $outletId === '') {
                throw new InvalidArgumentException('Outlet scope requires a selected outlet.');
            }
            $found = false;
            foreach ($authorizedOutlets as $outlet) {
                if ((string) ($outlet['id'] ?? '') === $outletId
                    && strtoupper((string) ($outlet['company_code'] ?? '')) === $company) {
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                throw new InvalidArgumentException('Outlet does not belong to selected authorized company.');
            }
        }

        return [
            'source_chamber' => $origin,
            'filter_chamber' => $origin === 'HUMAN_RESOURCE' ? 'OPERASIONAL' : $origin,
            // Approval must follow source chamber; HR visual filter exception is NOT an approval override.
            'approval_chamber' => $origin,
            'scope_type' => $scope,
            'company_code' => $company,
            'outlet_id' => $scope === 'OUTLET' ? $outletId : null,
            'chamber_locked' => true,
            'company_locked' => $origin !== 'OPERASIONAL',
            'scope_locked' => $origin !== 'OPERASIONAL',
        ];
    }
}
