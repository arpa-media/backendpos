<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';
require_once dirname(__DIR__, 2) . '/app/Domain/PurchasingV2/FundRequestV2DecisionPolicy.php';
require_once dirname(__DIR__, 2) . '/app/Domain/PurchasingV2/FundRequestV2StateMachine.php';

use App\Domain\PurchasingV2\FundRequestV2DecisionPolicy as Policy;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
}

function allowed(array $doc, array $actor, string $action, array $grants, array $reviewers = []): bool
{
    try {
        Policy::assertAllowed($doc, $actor, $action, $grants, $reviewers);
        return true;
    } catch (DomainException) {
        return false;
    }
}

$doc = [
    'requester_user_id' => 'requester', 'company_code' => 'BKJB',
    'source_chamber' => 'HUMAN_RESOURCE', 'category_code' => 'PURCHASE',
];
$actor = [
    'id' => 'requester', 'active' => true, 'company_member' => true,
    'company_code' => 'BKJB', 'origin_chamber_member' => true,
    'ga_chamber_member' => false, 'is_assigned_executive' => false,
    'is_finance_reviewer' => false, 'is_finance_approver' => false,
    'admin_default' => false,
];
$create = Catalog::requestPermission('HUMAN_RESOURCE', 'create');
check($create !== null, 'HR create permission exists');
check(allowed($doc, $actor, 'SUBMIT', [$create]), 'HR requester may submit with BOTH server grants');
check(!allowed($doc, $actor, 'SUBMIT', []), 'No menu grant must deny');
check(!allowed($doc, [...$actor, 'company_code'=>'MDMF'], 'SUBMIT', [$create]), 'Cross-company deny');
check(!allowed($doc, [...$actor, 'origin_chamber_member'=>false], 'SUBMIT', [$create]), 'Missing chamber assignment deny');
check(!allowed($doc, [...$actor, 'active'=>false], 'SUBMIT', [$create]), 'Inactive user deny');
check(!allowed($doc, [...$actor, 'id'=>'other'], 'SUBMIT', [$create]), 'No acting on another requester');
check(!allowed($doc, $actor, 'EXECUTIVE_APPROVE', [Catalog::approvalPermission('executive')]), 'Self approval deny');

$executive = [...$actor, 'id'=>'executive', 'is_assigned_executive'=>true];
check(allowed($doc, $executive, 'EXECUTIVE_APPROVE', [Catalog::approvalPermission('executive')]), 'Exact PT/chamber exec approval');
check(!allowed($doc, [...$executive, 'is_assigned_executive'=>false], 'EXECUTIVE_APPROVE', [Catalog::approvalPermission('executive')]), 'Not executive of this chamber');
check(!allowed($doc, $executive, 'EXECUTIVE_APPROVE', []), 'Exec without Access Matrix grant deny');
$admin = [...$actor, 'id'=>'admin', 'admin_default'=>true];
check(allowed($doc, $admin, 'EXECUTIVE_APPROVE', [Catalog::approvalPermission('admin_override')]), 'Explicit ADMIN/DEFAULT override');
check(allowed($doc, [...$admin, 'company_member'=>false], 'EXECUTIVE_APPROVE', [Catalog::approvalPermission('admin_override')]), 'Admin DEFAULT explicitly scoped global override');
check(!allowed($doc, [...$admin, 'company_member'=>false], 'SUBMIT', [$create]), 'Admin global override must not create requester request');
check(!allowed($doc, $admin, 'EXECUTIVE_APPROVE', []), 'Admin default without grant denied');
check(!allowed($doc, [...$admin, 'admin_default'=>false], 'EXECUTIVE_APPROVE', [Catalog::approvalPermission('admin_override')]), 'Not actual ADMIN/DEFAULT denied');

$reviewer = [...$actor, 'id'=>'reviewer', 'is_finance_reviewer'=>true];
$approver = [...$actor, 'id'=>'approver', 'is_finance_approver'=>true];
check(allowed($doc, $reviewer, 'REVIEWER_APPROVE', [Catalog::approvalPermission('reviewer')]), 'Finance reviewer');
check(!allowed($doc, $reviewer, 'APPROVER_APPROVE', [Catalog::approvalPermission('reviewer')]), 'Reviewer cannot approve as approver');
check(allowed($doc, $approver, 'APPROVER_APPROVE', [Catalog::approvalPermission('approver')]), 'Independent Finance approver');
check(!allowed($doc, $approver, 'APPROVER_APPROVE', [Catalog::approvalPermission('approver')], ['approver']), 'Same request reviewer may not approve');
check(!allowed($doc, [...$approver, 'company_member'=>false], 'APPROVER_APPROVE', [Catalog::approvalPermission('approver')]), 'No company membership');
check(!allowed($doc, $approver, 'SETTLE', [Catalog::approvalPermission('approver')]), 'System-only financial SETTLE');

$gaDoc = [...$doc, 'category_code'=>'SERVICE'];
$ga = [...$actor, 'id'=>'ga', 'ga_chamber_member'=>true];
check(allowed($gaDoc, $ga, 'GA_SUBMIT', [Catalog::approvalPermission('ga')]), 'GA can act on service');
check(!allowed($doc, $ga, 'GA_SUBMIT', [Catalog::approvalPermission('ga')]), 'GA cannot intercept purchase');
check(allowed($gaDoc, $ga, 'REALIZATION_SUBMIT', [Catalog::approvalPermission('ga')]), 'GA delegated realization of service');
check(!allowed($gaDoc, $ga, 'REALIZATION_CONFIRM', [Catalog::approvalPermission('ga')]), 'GA may not sign requester final realization confirmation');
check(!allowed($doc, $ga, 'REALIZATION_SUBMIT', [Catalog::approvalPermission('ga')]), 'GA cannot realize purchase');

$seen = array_keys(Catalog::ACTION_CLASSES);
foreach (['PURCHASE', 'ASSET', 'SERVICE'] as $category) {
    foreach (Machine::availableActions('DRAFT', $category, 'PENGAJUAN') as $action) {
        check(in_array($action, $seen, true), 'Unclassified action '.$action);
    }
}
check(count(Catalog::CHAMBERS) === 7, 'Exactly seven chamber access rows');
check(count(Catalog::menus()) === 12, 'Seven entry menus plus five approval menus');
check(count(Catalog::permissions()) === 24, 'Permission count matches catalog');

// Full state machine action coverage by graph traversal. A missing class is fail closed.
$queue = [['DRAFT','PURCHASE'],['DRAFT','ASSET']];
$visited = [];
while ($queue) {
    [$state,$category] = array_shift($queue);
    $key = $state.'|'.$category;
    if (isset($visited[$key])) continue;
    $visited[$key] = true;
    foreach (Machine::availableActions($state, $category, 'PENGAJUAN') as $action) {
        check(Catalog::actionClass($action) !== null, 'Unmapped transition ' . $action);
        $queue[] = [Machine::next($state, $action, $category, 'PENGAJUAN'), $category];
    }
}

echo "PASS I03: 7 chamber menus, 5 approval menus; role/company separation and action graph checks.\n";
