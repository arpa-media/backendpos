<?php

declare(strict_types=1);

require_once __DIR__ . '/../../app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';
require_once __DIR__ . '/../../app/Domain/PurchasingV2/FundRequestV2DecisionPolicy.php';
require_once __DIR__ . '/../../app/Domain/PurchasingV2/FundRequestV2StateMachine.php';
require_once __DIR__ . '/../../app/Services/PurchasingV2/FundRequestV2FinanceReviewerService.php';

use App\Domain\PurchasingV2\FundRequestV2DecisionPolicy as Policy;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Services\PurchasingV2\FundRequestV2FinanceReviewerService as Service;

function i07Check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function i07Denied(callable $fn, string $message): void {
    try { $fn(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Expected denied: ' . $message);
}
$document = ['requester_user_id' => '01KP0000000000000000000001',
    'company_code' => 'BKJB', 'source_chamber' => 'OPERASIONAL', 'category_code' => 'PURCHASE'];
$reviewer = ['id' => '01KP0000000000000000000002', 'active' => true,
    'company_code' => 'BKJB', 'company_member' => true, 'is_finance_reviewer' => true];
$grant = ['purchasing_v2.approval.finance_reviewer.process'];
Policy::assertAllowed($document, $reviewer, 'REVIEWER_APPROVE', $grant);
Policy::assertAllowed($document, $reviewer, 'REVIEWER_REJECT', $grant);
i07Denied(fn () => Policy::assertAllowed($document, $reviewer, 'REVIEWER_APPROVE', []), 'without grant');
i07Denied(fn () => Policy::assertAllowed($document, [...$reviewer, 'is_finance_reviewer' => false], 'REVIEWER_APPROVE', $grant), 'not assigned Finance Reviewer');
i07Denied(fn () => Policy::assertAllowed($document, [...$reviewer, 'company_code' => 'APB'], 'REVIEWER_APPROVE', $grant), 'wrong PT');
i07Denied(fn () => Policy::assertAllowed($document, [...$reviewer, 'id' => $document['requester_user_id']], 'REVIEWER_APPROVE', $grant), 'self-review');
i07Check(Machine::next('FINANCE_REVIEW', 'REVIEWER_APPROVE', 'PURCHASE', 'PENGAJUAN') === 'FINANCE_APPROVAL', 'review approve transition');
i07Check(Machine::next('FINANCE_REVIEW', 'REVIEWER_REJECT', 'PURCHASE', 'PENGAJUAN') === 'REJECTED_BY_REVIEWER', 'review reject transition');
i07Check(Machine::next('REJECTED_BY_REVIEWER', 'REVISE_REQUEST', 'PURCHASE', 'PENGAJUAN') === 'DRAFT', 'reviewer reject rework');
i07Denied(fn () => Machine::next('GA_REVIEW', 'REVIEWER_APPROVE', 'SERVICE', 'PENGAJUAN'), 'skip GA');
i07Denied(fn () => Machine::next('FINANCE_REVIEW', 'REVIEWER_APPROVE', 'PURCHASE', 'REIMBURSE'), 'reimburse blocked');
i07Check(Service::date('2026-11-30') === '2026-11-30', 'valid date');
i07Check(Service::date('2026-02-29') === null, 'bad leap day');
i07Check(Service::date('2028-02-29') === '2028-02-29', 'valid leap day');
i07Check(Service::date('today') === null, 'date injection');
Service::assertRequestInput('01KP0000000000000000000001', 2, 'i07-review-0001');
i07Denied(fn () => Service::assertRequestInput('invalid', 2, 'i07-review-0001'), 'bad request id');
i07Denied(fn () => Service::assertRequestInput('01KP0000000000000000000001', -1, 'i07-review-0001'), 'bad version');
$code = file_get_contents(__DIR__ . '/../../app/Services/PurchasingV2/FundRequestV2FinanceReviewerService.php');
i07Check(str_contains($code, "->where('ta.account_type', 'BANK')"), 'bank-only funding');
i07Check(str_contains($code, 'lockForUpdate()'), 'atomic lock');
i07Check(!str_contains($code, 'finance_general_postings') && !str_contains($code, 'pur_purchase_orders'), 'no financial posting');
echo "PASS I07 Reviewer policy, state, input and no-posting contract\n";
