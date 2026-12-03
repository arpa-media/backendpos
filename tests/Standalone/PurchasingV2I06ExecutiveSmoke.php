<?php

declare(strict_types=1);

require_once __DIR__ . '/../../app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';
require_once __DIR__ . '/../../app/Domain/PurchasingV2/FundRequestV2DecisionPolicy.php';
require_once __DIR__ . '/../../app/Domain/PurchasingV2/FundRequestV2StateMachine.php';
require_once __DIR__ . '/../../app/Services/PurchasingV2/FundRequestV2ExecutiveService.php';

use App\Domain\PurchasingV2\FundRequestV2DecisionPolicy as Policy;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Services\PurchasingV2\FundRequestV2ExecutiveService as Service;

function check(bool $yes, string $desc): void { if (!$yes) throw new RuntimeException($desc); }
function denied(callable $fn, string $desc): void {
    try { $fn(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Expected DENY: ' . $desc);
}

$req = [
    'requester_user_id' => '01KP0000000000000000000001', 'company_code' => 'BKJB',
    'source_chamber' => 'HUMAN_RESOURCE', 'category_code' => 'PURCHASE',
];
$exec = [
    'id' => '01KP0000000000000000000002', 'active' => true, 'company_code' => 'BKJB',
    'company_member' => true, 'is_assigned_executive' => true,
];
$grant = ['purchasing_v2.approval.executive.process'];
Policy::assertAllowed($req, $exec, 'EXECUTIVE_APPROVE', $grant);
Policy::assertAllowed($req, $exec, 'EXECUTIVE_REJECT', $grant);
denied(fn () => Policy::assertAllowed($req, $exec, 'EXECUTIVE_APPROVE', []), 'no process grant');
denied(fn () => Policy::assertAllowed($req, [...$exec, 'is_assigned_executive' => false], 'EXECUTIVE_APPROVE', $grant), 'wrong chamber role');
denied(fn () => Policy::assertAllowed($req, [...$exec, 'company_code' => 'APB'], 'EXECUTIVE_APPROVE', $grant), 'wrong PT');
denied(fn () => Policy::assertAllowed($req, [...$exec, 'id' => $req['requester_user_id']], 'EXECUTIVE_APPROVE', $grant), 'self approval');
$admin = [...$exec, 'company_member' => false, 'is_assigned_executive' => false, 'admin_default' => true];
Policy::assertAllowed($req, $admin, 'EXECUTIVE_APPROVE', ['purchasing_v2.approval.admin_override.process']);
denied(fn () => Policy::assertAllowed($req, $admin, 'EXECUTIVE_APPROVE', $grant), 'admin override without permission');
check(Machine::next('SUBMITTED', 'EXECUTIVE_APPROVE', 'PURCHASE', 'PENGAJUAN') === 'EXECUTIVE_APPROVED', 'approve state');
check(Machine::next('EXECUTIVE_APPROVED', 'ROUTE_TO_FINANCE', 'PURCHASE', 'PENGAJUAN') === 'FINANCE_REVIEW', 'finance route');
check(Machine::next('EXECUTIVE_APPROVED', 'ROUTE_TO_GA', 'SERVICE', 'PENGAJUAN') === 'GA_REVIEW', 'ga route');
check(Machine::next('SUBMITTED', 'EXECUTIVE_REJECT', 'ASSET', 'PENGAJUAN') === 'REJECTED_BY_EXECUTIVE', 'reject state');
check(Machine::next('REJECTED_BY_EXECUTIVE', 'REVISE_REQUEST', 'ASSET', 'PENGAJUAN') === 'DRAFT', 'reopen state');
denied(fn () => Machine::next('EXECUTIVE_APPROVED', 'ROUTE_TO_FINANCE', 'ASSET', 'PENGAJUAN'), 'skip GA');
denied(fn () => Machine::next('SUBMITTED', 'EXECUTIVE_APPROVE', 'PURCHASE', 'REIMBURSE'), 'reimburse premature');
Service::assertRequestInput('01KP0000000000000000000001', 0, 'i06-attempt-0001');
denied(fn () => Service::assertRequestInput('not-ulid', 0, 'i06-attempt-0001'), 'bad ID');
denied(fn () => Service::assertRequestInput('01KP0000000000000000000001', -1, 'i06-attempt-0001'), 'bad lock version');
denied(fn () => Service::assertRequestInput('01KP0000000000000000000001', 0, 'x'), 'bad idem');
echo "PASS I06 access-policy + state-machine + request-contract smoke\n";
