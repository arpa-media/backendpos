<?php

declare(strict_types=1);

// Dependency-free contract smoke test (run from project root with PHP CLI).
require_once __DIR__ . '/../../app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';
require_once __DIR__ . '/../../app/Domain/PurchasingV2/FundRequestV2DecisionPolicy.php';
require_once __DIR__ . '/../../app/Services/PurchasingV2/FundRequestV2V4I01ExecutiveScopeService.php';

use App\Domain\PurchasingV2\FundRequestV2DecisionPolicy;
use App\Services\PurchasingV2\FundRequestV2V4I01ExecutiveScopeService as Scope;

function expectV4I01(bool $pass, string $name): void
{
    if (!$pass) throw new RuntimeException('FAIL: ' . $name);
    echo 'PASS: ' . $name . PHP_EOL;
}
function allowsV4I01(array $document, array $actor, array $grants): bool
{
    try {
        FundRequestV2DecisionPolicy::assertAllowed($document, $actor, 'EXECUTIVE_APPROVE', $grants);
        return true;
    } catch (DomainException) {
        return false;
    }
}
expectV4I01(Scope::matchesHrAssignment('EXECUTIVE', 'HR'), 'Primary EXECUTIVE / HR recognized');
expectV4I01(Scope::matchesHrAssignment('executive', 'human resources'), 'HR legacy alias recognized');
expectV4I01(!Scope::matchesHrAssignment('EXECUTIVE', 'FINANCE'), 'Finance executive cannot use HR bridge');
expectV4I01(!Scope::matchesHrAssignment('HUMAN_RESOURCE', 'DEFAULT'), 'Default HR requester is not approver');

$doc = ['requester_user_id' => 'requester', 'company_code' => 'BKJB',
    'source_chamber' => 'HUMAN_RESOURCE', 'category_code' => 'PURCHASE'];
$actor = ['id' => 'exec', 'company_code' => 'BKJB', 'active' => true,
    'company_member' => true, 'is_assigned_executive' => true, 'admin_default' => false];
$grant = ['purchasing_v2.approval.executive.process'];
expectV4I01(allowsV4I01($doc, $actor, $grant), 'Executive HR approved when effective grant exists');
expectV4I01(!allowsV4I01($doc, $actor, []), 'No process grant -> denied');
expectV4I01(!allowsV4I01($doc, array_replace($actor, ['id' => 'requester']), $grant), 'Self approval -> denied');
expectV4I01(!allowsV4I01($doc, array_replace($actor, ['company_code' => 'MDMF']), $grant), 'Wrong PT -> denied');
expectV4I01(!allowsV4I01($doc, array_replace($actor, ['is_assigned_executive' => false]), $grant), 'No active executive scope -> denied');
$admin = ['id' => 'admin', 'company_code' => 'BKJB', 'active' => true,
    'company_member' => false, 'admin_default' => true, 'is_assigned_executive' => false];
$adminGrant = ['purchasing_v2.approval.admin_override.process'];
expectV4I01(allowsV4I01($doc, $admin, $adminGrant), 'Admin Default explicit approval grant -> allowed');
expectV4I01(!allowsV4I01($doc, $admin, []), 'Admin without explicit grant -> denied');
expectV4I01(!allowsV4I01($doc, array_replace($admin, ['id' => 'requester']), $adminGrant), 'Admin cannot approve own request');
