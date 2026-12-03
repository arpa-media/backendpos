<?php

declare(strict_types=1);

/**
 * Standalone deterministic smoke test for the existing pure decision policy
 * and the V4 origin-level mapping used by I01's new candidate resolver.
 * No database, Laravel boot, network, grants or mutations required.
 * Run: php backend/tests/V5/I01_PRV2_Approval_Smoke.php
 * NOTE: this does not replace a live integration test with actual BKJB users.
 */

require_once __DIR__ . '/../../app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';
require_once __DIR__ . '/../../app/Domain/PurchasingV2/FundRequestV2DecisionPolicy.php';
require_once __DIR__ . '/../../app/Services/PurchasingV2/FundRequestV2V4I01Hf01Scope.php';

use App\Domain\PurchasingV2\FundRequestV2DecisionPolicy;
use App\Services\PurchasingV2\FundRequestV2V4I01Hf01Scope;

$doc = [
    'requester_user_id' => 'HR-DEFAULT-BKJB',
    'company_code' => 'BKJB',
    'source_chamber' => 'HUMAN_RESOURCE',
    'category_code' => 'PURCHASE',
];
$actor = [
    'id' => 'EXECUTIVE-HR-BKJB', 'active' => true,
    'company_code' => 'BKJB', 'company_member' => true,
    'is_assigned_executive' => true, 'admin_default' => false,
];
$grants = ['purchasing_v2.approval.executive.process'];
$passed = 0;
function check(string $label, bool $mustAllow, array $doc, array $actor, array $grants): void
{
    global $passed;
    $allowed = false;
    try {
        FundRequestV2DecisionPolicy::assertAllowed($doc, $actor, 'EXECUTIVE_APPROVE', $grants);
        $allowed = true;
    } catch (DomainException) {
        $allowed = false;
    }
    if ($allowed !== $mustAllow) {
        throw new RuntimeException('FAILED ' . $label . ': actual=' . ($allowed ? 'ALLOW' : 'DENY'));
    }
    $passed++;
    echo 'PASS ' . $label . PHP_EOL;
}
check('HR BKJB matched Executive HR', true, $doc, $actor, $grants);
check('self approval denied', false, $doc, [...$actor, 'id' => $doc['requester_user_id']], $grants);
check('cross PT denied', false, $doc, [...$actor, 'company_code' => 'MDMF'], $grants);
check('without active company membership denied', false, $doc, [...$actor, 'company_member' => false], $grants);
check('without assigned executive denied', false, $doc, [...$actor, 'is_assigned_executive' => false], $grants);
check('without process grant denied', false, $doc, $actor, []);
check('admin default cannot self-approve', false, $doc,
    ['id' => $doc['requester_user_id'], 'active' => true, 'company_code' => 'BKJB',
        'admin_default' => true, 'company_member' => false, 'is_assigned_executive' => false],
    ['purchasing_v2.approval.admin_override.process']);

foreach ([
    ['EXECUTIVE', 'HR', 'HUMAN_RESOURCE', true],
    ['EXECUTIVE', 'HUMAN_RESOURCE', 'HUMAN_RESOURCE', true],
    ['EXECUTIVE', 'HR', 'FINANCE', false],
    ['EXECUTIVE', 'FINANCE', 'HUMAN_RESOURCE', false],
    ['HR', 'HR', 'HUMAN_RESOURCE', false],
] as [$role, $level, $chamber, $expected]) {
    $actual = FundRequestV2V4I01Hf01Scope::matches($role, $level, $chamber);
    if ($actual !== $expected) throw new RuntimeException("FAILED origin scope $role/$level/$chamber");
    $passed++;
}
echo "PASS $passed pure-policy / origin mapping cases. Live DB scenario tests remain required.\n";
