<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use DomainException;

/**
 * Pure logic, no DB, no Spatie calls. The integration adapter MUST supply all
 * actor flags and grants from server-side DB/Spatie, never request payloads.
 */
final class FundRequestV2DecisionPolicy
{
    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $actor
     * @param list<string> $grants Effective Access Matrix AND Spatie intersection
     * @param list<string> $previousFinanceReviewers Reviewer user ids from audit events
     */
    public static function assertAllowed(
        array $document,
        array $actor,
        string $action,
        array $grants,
        array $previousFinanceReviewers = [],
    ): void {
        $deny = static function (): never {
            throw new DomainException('Purchasing V2 action is not authorized for this user, chamber, company or stage.');
        };
        $action = strtoupper(trim($action));
        $class = Catalog::actionClass($action);
        if ($class === null || $class === 'system') $deny();
        $actorId = (string) ($actor['id'] ?? '');
        $requesterId = (string) ($document['requester_user_id'] ?? '');
        $companyCode = strtoupper(trim((string) ($document['company_code'] ?? '')));
        $chamber = strtoupper(trim((string) ($document['source_chamber'] ?? '')));
        if ($actorId === '' || $requesterId === '' || $companyCode === '' || $chamber === ''
            || !isset(Catalog::CHAMBERS[$chamber])
            || !in_array($companyCode, ['BKJB','MDMF','APB'], true)
            || empty($actor['active'])
            || ($actor['company_code'] ?? '') !== $companyCode) $deny();
        // ADMIN/DEFAULT has global PT reach in the existing V17 navigation,
        // but only for explicit executive override with a dedicated matrix grant.
        $mayUseGlobalAdminOverride = $class === 'executive'
            && !empty($actor['admin_default'])
            && in_array((string) Catalog::approvalPermission('admin_override'), $grants, true);
        if (empty($actor['company_member']) && !$mayUseGlobalAdminOverride) $deny();

        if ($class === 'requester' || $class === 'executor') {
            $sourcePermission = Catalog::requestPermission($chamber, 'create');
            $isOwner = hash_equals($requesterId, $actorId)
                && !empty($actor['origin_chamber_member'])
                && $sourcePermission !== null
                && in_array($sourcePermission, $grants, true);
            $isGaDelegate = $class === 'executor'
                && $action !== 'REALIZATION_CONFIRM' // Requester owns final confirmation, not GA
                && in_array((string) ($document['category_code'] ?? ''), ['ASSET', 'SERVICE'], true)
                && !empty($actor['ga_chamber_member'])
                && in_array((string) Catalog::approvalPermission('ga'), $grants, true);
            if (!$isOwner && !$isGaDelegate) $deny();
            return;
        }

        // All review/approval decisions require separation from the requester.
        if (hash_equals($requesterId, $actorId)) $deny();

        if ($class === 'executive') {
            $canExecutive = !empty($actor['is_assigned_executive'])
                && in_array((string) Catalog::approvalPermission('executive'), $grants, true);
            $canCrossChamber = !empty($actor['is_cross_chamber_executive'])
                && in_array('purchasing_v2.approval.executive_cross_chamber.view', $grants, true)
                && in_array('purchasing_v2.approval.executive_cross_chamber.process', $grants, true);
            $canAdminDefault = !empty($actor['admin_default'])
                && in_array((string) Catalog::approvalPermission('admin_override'), $grants, true);
            if (!$canExecutive && !$canCrossChamber && !$canAdminDefault) $deny();
            return;
        }
        if ($class === 'ga') {
            if (!in_array((string) ($document['category_code'] ?? ''), ['ASSET','SERVICE'], true)
                || empty($actor['ga_chamber_member'])
                || !in_array((string) Catalog::approvalPermission('ga'), $grants, true)) $deny();
            return;
        }
        // ERP_RA_V1_I08_DUAL_ROLE_RELEASE: explicit action rights, independent of PR approval rights.
        if ($class === 'release') {
            if (empty($actor['is_finance_reviewer']) && empty($actor['is_finance_approver'])) $deny();
            if (!in_array('purchasing_v2.finance.release.view', $grants, true)
                || !in_array('purchasing_v2.finance.release.process', $grants, true)) $deny();
            // Global PT, requester SoD, actor active and company_member are already checked above.
            return;
        }
        if ($class === 'reviewer' || $class === 'approver') {
            $key = $class === 'reviewer' ? 'is_finance_reviewer' : 'is_finance_approver';
            if (empty($actor[$key])
                || !in_array((string) Catalog::approvalPermission($class), $grants, true)) $deny();
            // A reviewer of this exact request must not become its finance approver.
            if ($class === 'approver' && in_array($actorId, $previousFinanceReviewers, true)) $deny();
            return;
        }
        $deny();
    }
}
