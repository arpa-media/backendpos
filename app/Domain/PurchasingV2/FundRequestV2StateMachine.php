<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use DomainException;

/**
 * I02 business graph. Pure function: NO authorization, payment, accounting, or DB write.
 * Only PENGAJUAN is modeled here. REIMBURSE stays explicitly blocked until I16.
 */
final class FundRequestV2StateMachine
{
    public const INITIAL_STATUS = 'DRAFT';

    /** @var array<string, array<string, string>> */
    private const GRAPH = [
        'DRAFT' => ['SUBMIT' => 'SUBMITTED'],
        'SUBMITTED' => [
            'EXECUTIVE_APPROVE' => 'EXECUTIVE_APPROVED',
            'EXECUTIVE_REJECT' => 'REJECTED_BY_EXECUTIVE',
        ],
        'REJECTED_BY_EXECUTIVE' => ['REVISE_REQUEST' => 'DRAFT'],
        'EXECUTIVE_APPROVED' => [
            'ROUTE_TO_GA' => 'GA_REVIEW',
            'ROUTE_TO_FINANCE' => 'FINANCE_REVIEW',
        ],
        'GA_REVIEW' => [
            'GA_SUBMIT' => 'FINANCE_REVIEW',
            'GA_RETURN' => 'REVISION_REQUIRED',
        ],
        'FINANCE_REVIEW' => [
            'REVIEWER_APPROVE' => 'FINANCE_APPROVAL',
            'REVIEWER_REJECT' => 'REJECTED_BY_REVIEWER',
        ],
        'REJECTED_BY_REVIEWER' => ['REVISE_REQUEST' => 'DRAFT'],
        'FINANCE_APPROVAL' => [
            'APPROVER_APPROVE' => 'PO_ISSUED',
            'APPROVER_REJECT' => 'REJECTED_BY_APPROVER',
        ],
        'REJECTED_BY_APPROVER' => ['REVIEWER_REWORK' => 'FINANCE_REVIEW'],
        'PO_ISSUED' => ['RECORD_RELEASE' => 'FUNDS_RELEASED'],
        'FUNDS_RELEASED' => ['REALIZATION_SUBMIT' => 'REALIZATION_SUBMITTED'],
        'REALIZATION_SUBMITTED' => [
            'I12_ACCEPTANCE_COMPLETE' => 'GR_COMPLETED', // Finalized atomically by tax approval after evidence gates.
            'CLASSIFY_EQUAL' => 'FINAL_REVIEW',
            'CLASSIFY_SHORTFALL' => 'SHORTFALL_APPROVAL',
            'CLASSIFY_SURPLUS' => 'SURPLUS_RETURN_VERIFICATION', // HF04B: Reviewer selects PT bank; no separate bank approval.
            'REQUEST_TAX_DOCUMENTS' => 'TAX_DOCUMENTS_REQUIRED',
        ],
        'SHORTFALL_APPROVAL' => [
            'SHORTFALL_RELEASE' => 'SHORTFALL_RELEASED',
            'SHORTFALL_REJECT' => 'REALIZATION_SUBMITTED',
        ],
        'SHORTFALL_RELEASED' => ['REALIZATION_CONFIRM' => 'FINAL_REVIEW'],
        'SURPLUS_RETURN_PENDING' => [
            'APPROVE_RETURN' => 'SURPLUS_RETURN_VERIFICATION',
            'BANK_SELECTION_CUTOVER' => 'SURPLUS_RETURN_VERIFICATION', // Explicit legacy pending migration only.
            'RETURN_REJECT' => 'REALIZATION_SUBMITTED',
        ],
        'SURPLUS_RETURN_VERIFICATION' => [
            'VERIFY_RETURN' => 'FINAL_REVIEW',
            'RETURN_CORRECTION' => 'SURPLUS_RETURN_PENDING',
        ],
        'TAX_DOCUMENTS_REQUIRED' => ['DOCUMENTS_SUPPLIED' => 'REALIZATION_SUBMITTED'],
        'FINAL_REVIEW' => [
            'I12_ACCEPTANCE_COMPLETE' => 'GR_COMPLETED',
            'FINAL_REVIEWER_APPROVE' => 'FINAL_APPROVAL',
            'FINAL_REVIEWER_RETURN' => 'REALIZATION_CORRECTION_REQUIRED',
            'REQUEST_TAX_DOCUMENTS' => 'TAX_DOCUMENTS_REQUIRED',
        ],
        'REVISION_REQUIRED' => ['REVISE_REQUEST' => 'DRAFT'],
        'REALIZATION_CORRECTION_REQUIRED' => ['RESUBMIT_REALIZATION' => 'REALIZATION_SUBMITTED'],
        'FINAL_APPROVAL' => [
            'I12_ACCEPTANCE_COMPLETE' => 'GR_COMPLETED', // ERP_PD_FLOW_V2_I12_COMPLETION
            'FINAL_APPROVER_APPROVE' => 'GR_COMPLETED',
            'FINAL_APPROVER_REJECT' => 'FINAL_REVIEW',
        ],
        'GR_COMPLETED' => ['SETTLE' => 'SETTLED'],
        'SETTLED' => [],
    ];

    /** Irreversible or money-sensitive actions cannot persist without a bound evidence guard. */
    public const EVIDENCE_ACTIONS = [
        'APPROVER_APPROVE', 'RECORD_RELEASE', 'SHORTFALL_RELEASE',
        'APPROVE_RETURN', 'VERIFY_RETURN', 'FINAL_APPROVER_APPROVE', 'SETTLE',
        'I12_ACCEPTANCE_COMPLETE', // ERP_PD_FLOW_V2_I12_EVIDENCE
    ];

    /** Reject/return action must include an explanation. */
    public const REASON_REQUIRED_ACTIONS = [
        'EXECUTIVE_REJECT', 'GA_RETURN', 'REVIEWER_REJECT', 'APPROVER_REJECT',
        'RETURN_CORRECTION', 'FINAL_REVIEWER_RETURN', 'FINAL_APPROVER_REJECT',
        'SHORTFALL_REJECT', 'RETURN_REJECT',
    ];

    public static function next(string $status, string $action, string $category, string $mode): string
    {
        $status = strtoupper(trim($status));
        $action = strtoupper(trim($action));
        $category = strtoupper(trim($category));
        $mode = strtoupper(trim($mode));

        if ($mode !== 'PENGAJUAN') {
            throw new DomainException('Reimburse workflow is not active before I16.');
        }

        $ga = in_array($category, ['ASSET', 'SERVICE'], true);
        $other = in_array($category, ['PURCHASE', 'TRANSPORT_ACCOMMODATION', 'RESEARCH_TRAINING'], true);
        if (! $ga && ! $other) {
            throw new DomainException('Unknown Fund Request V2 category.');
        }
        if (! array_key_exists($status, self::GRAPH)
            || ! array_key_exists($action, self::GRAPH[$status])) {
            throw new DomainException('Invalid Fund Request V2 state transition.');
        }
        if ($action === 'ROUTE_TO_GA' && ! $ga) {
            throw new DomainException('Only Asset/Service may enter GA review.');
        }
        if ($action === 'ROUTE_TO_FINANCE' && $ga) {
            throw new DomainException('Asset/Service must pass GA review.');
        }

        return self::GRAPH[$status][$action];
    }

    /** @return list<string> */
    public static function availableActions(string $status, string $category, string $mode): array
    {
        $candidates = self::GRAPH[strtoupper(trim($status))] ?? [];
        $actions = [];
        foreach (array_keys($candidates) as $action) {
            try {
                self::next($status, $action, $category, $mode);
                $actions[] = $action;
            } catch (DomainException) {
                // Deliberately exclude actions incompatible with category/mode.
            }
        }
        return $actions;
    }
}
