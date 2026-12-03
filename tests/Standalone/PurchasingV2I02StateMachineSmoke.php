<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/Domain/PurchasingV2/FundRequestV2StateMachine.php';

use App\Domain\PurchasingV2\FundRequestV2StateMachine as M;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException('FAIL ' . $message);
    }
};
$reject = static function (callable $callback, string $name) use ($assert): void {
    try {
        $callback();
    } catch (DomainException) {
        return;
    }
    $assert(false, $name . ' must fail');
};

$assert(M::next('DRAFT', 'SUBMIT', 'PURCHASE', 'PENGAJUAN') === 'SUBMITTED', 'draft submit');
$assert(M::next('SUBMITTED', 'EXECUTIVE_APPROVE', 'PURCHASE', 'PENGAJUAN') === 'EXECUTIVE_APPROVED', 'exec approval');
$assert(M::next('EXECUTIVE_APPROVED', 'ROUTE_TO_FINANCE', 'PURCHASE', 'PENGAJUAN') === 'FINANCE_REVIEW', 'non GA route');
$assert(M::next('EXECUTIVE_APPROVED', 'ROUTE_TO_GA', 'ASSET', 'PENGAJUAN') === 'GA_REVIEW', 'asset GA route');
$assert(M::next('EXECUTIVE_APPROVED', 'ROUTE_TO_GA', 'SERVICE', 'PENGAJUAN') === 'GA_REVIEW', 'service GA route');
$assert(M::next('GA_REVIEW', 'GA_RETURN', 'ASSET', 'PENGAJUAN') === 'REVISION_REQUIRED', 'GA return');
$assert(M::next('REVISION_REQUIRED', 'REVISE_REQUEST', 'ASSET', 'PENGAJUAN') === 'DRAFT', 'GA revision to draft');
$assert(M::next('FINAL_REVIEW', 'FINAL_REVIEWER_RETURN', 'PURCHASE', 'PENGAJUAN') === 'REALIZATION_CORRECTION_REQUIRED', 'realization correction separate');
$assert(M::next('REALIZATION_CORRECTION_REQUIRED', 'RESUBMIT_REALIZATION', 'PURCHASE', 'PENGAJUAN') === 'REALIZATION_SUBMITTED', 'realization revision');
$assert(M::next('REALIZATION_SUBMITTED', 'CLASSIFY_SHORTFALL', 'PURCHASE', 'PENGAJUAN') === 'SHORTFALL_APPROVAL', 'shortfall');
$assert(M::next('REALIZATION_SUBMITTED', 'CLASSIFY_SURPLUS', 'PURCHASE', 'PENGAJUAN') === 'SURPLUS_RETURN_PENDING', 'surplus');
$assert(M::next('REALIZATION_SUBMITTED', 'CLASSIFY_EQUAL', 'PURCHASE', 'PENGAJUAN') === 'FINAL_REVIEW', 'equal');
$assert(M::next('GR_COMPLETED', 'SETTLE', 'PURCHASE', 'PENGAJUAN') === 'SETTLED', 'terminal settlement');
$assert(M::availableActions('SETTLED', 'PURCHASE', 'PENGAJUAN') === [], 'settled terminal');
$assert(M::availableActions('EXECUTIVE_APPROVED', 'ASSET', 'PENGAJUAN') === ['ROUTE_TO_GA'], 'no finance bypass for asset');
$assert(M::availableActions('EXECUTIVE_APPROVED', 'PURCHASE', 'PENGAJUAN') === ['ROUTE_TO_FINANCE'], 'no GA bypass for purchase');
$assert(in_array('APPROVER_APPROVE', M::EVIDENCE_ACTIONS, true), 'PO evidence protected');
$assert(in_array('RECORD_RELEASE', M::EVIDENCE_ACTIONS, true), 'cash release protected');
$assert(in_array('SETTLE', M::EVIDENCE_ACTIONS, true), 'settlement protected');
$reject(static fn () => M::next('EXECUTIVE_APPROVED', 'ROUTE_TO_FINANCE', 'SERVICE', 'PENGAJUAN'), 'GA bypass');
$reject(static fn () => M::next('EXECUTIVE_APPROVED', 'ROUTE_TO_GA', 'PURCHASE', 'PENGAJUAN'), 'non GA route');
$reject(static fn () => M::next('SETTLED', 'SUBMIT', 'PURCHASE', 'PENGAJUAN'), 'terminal reuse');
$reject(static fn () => M::next('DRAFT', 'SUBMIT', 'PURCHASE', 'REIMBURSE'), 'reimburse not implemented');
$reject(static fn () => M::next('DRAFT', 'SUBMIT', 'STOCK', 'PENGAJUAN'), 'unknown V2 category');
$reject(static fn () => M::next('FINANCE_REVIEW', 'APPROVER_APPROVE', 'PURCHASE', 'PENGAJUAN'), 'skip reviewer');
$reject(static fn () => M::next('NOT_A_STATUS', 'SUBMIT', 'PURCHASE', 'PENGAJUAN'), 'status validation');

echo "PASS Purchasing V2 I02 pure workflow transitions (no Laravel/DB writes).\n";
