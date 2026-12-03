<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';
require_once __DIR__ . '/../../../app/Domain/PurchasingV2/FundRequestV2V6I04CrossChamberScopePolicy.php';
require_once __DIR__ . '/../../../app/Domain/PurchasingV2/FundRequestV2DecisionPolicy.php';

use App\Domain\PurchasingV2\FundRequestV2V6I04CrossChamberScopePolicy as Scope;
use App\Domain\PurchasingV2\FundRequestV2DecisionPolicy as Decision;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;

$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) throw new RuntimeException('FAILED: ' . $label);
    $checks++;
};
$scope = [
    'company_codes' => ['BKJB', 'APB'],
    'outlet_ids_by_company' => ['BKJB' => ['11'], 'APB' => ['88']],
];
$execHr = ['role' => 'EXECUTIVE', 'level' => 'HR'];
$check(Scope::permits($execHr, $scope, 'BKJB', 'FINANCE'), 'explicit central Executive HR may reach other chamber WITH grant separately');
$check(Scope::permits($execHr, $scope, 'BKJB', 'HUMAN_RESOURCE'), 'source chamber also included in central policy');
$check(!Scope::permits($execHr, $scope, 'MDMF', 'FINANCE'), 'no cross-PT access');
$check(!Scope::permits($execHr, $scope, 'BKJB', 'WAREHOUSE'), 'warehouse cannot be on BKJB');
$check(Scope::permits($execHr, $scope, 'APB', 'WAREHOUSE'), 'APB warehouse explicitly assigned');
$check(!Scope::permits($execHr, $scope, 'APB', 'BRAND', 'OUTLET', '88'), 'only Operasional can be outlet-scoped');
$check(Scope::permits($execHr, $scope, 'BKJB', 'OPERASIONAL', 'OUTLET', '11'), 'assigned outlet allowed');
$check(!Scope::permits($execHr, $scope, 'BKJB', 'OPERASIONAL', 'OUTLET', '99'), 'unassigned outlet blocked');
$check(!Scope::permits($execHr, $scope, 'BKJB', 'FINANCE', 'COMPANY', '11'), 'company scope cannot contain outlet');
$check(!Scope::permits(['role' => 'HR', 'level' => 'EXECUTIVE'], $scope, 'BKJB', 'FINANCE'), 'non-Executive role blocked');
$check(!Scope::permits(['role' => 'ADMIN', 'level' => 'DEFAULT'], $scope, 'BKJB', 'FINANCE'), 'admin not silently central Executive');
$check(!Scope::permits($execHr, ['company_codes' => []], 'BKJB', 'FINANCE'), 'no assigned PT fail closed');
$check(!Scope::permits($execHr, $scope, 'BKJB', 'INVALID'), 'invalid chamber blocked');
$menu = Catalog::menus()['pur-v2-approval-executive-cross-chamber'] ?? null;
$check($menu !== null && $menu['permission_view'] === 'purchasing_v2.approval.executive_cross_chamber.view', 'catalog view present');
$check($menu !== null && $menu['permission_update'] === 'purchasing_v2.approval.executive_cross_chamber.process', 'catalog process present');

$doc = ['requester_user_id' => 'u1', 'company_code' => 'BKJB', 'source_chamber' => 'FINANCE', 'category_code' => 'PURCHASE'];
$actor = ['id' => 'u2', 'active' => true, 'company_code' => 'BKJB', 'company_member' => true,
    'is_assigned_executive' => false, 'is_cross_chamber_executive' => true,
    'admin_default' => false, 'is_finance_reviewer' => false];
$view = 'purchasing_v2.approval.executive_cross_chamber.view';
$process = 'purchasing_v2.approval.executive_cross_chamber.process';
$allowed = static function (array $d, array $a, array $g): bool {
    try { Decision::assertAllowed($d, $a, 'EXECUTIVE_APPROVE', $g); return true; }
    catch (DomainException $ignored) { return false; }
};
$check($allowed($doc, $actor, [$view, $process]), 'cross-chamber process with explicit grants allowed');
$check(!$allowed($doc, $actor, [$view]), 'view-only cannot process');
$check(!$allowed($doc, $actor, [$process]), 'process-only cannot bypass missing view');
$check(!$allowed($doc, $actor, ['purchasing_v2.approval.executive.process']), 'normal Executive process does not grant cross-chamber');
$check(!$allowed($doc, [...$actor, 'id' => 'u1'], [$view, $process]), 'self-approval denied');
$check(!$allowed($doc, [...$actor, 'company_member' => false], [$view, $process]), 'company membership denied');
$check(!$allowed($doc, [...$actor, 'is_cross_chamber_executive' => false], [$view, $process]), 'cross scope denied');
$check(!$allowed([...$doc, 'company_code' => 'MDMF'], $actor, [$view, $process]), 'document/company mismatch denied');
$check(!$allowed($doc, [...$actor, 'active' => false], [$view, $process]), 'inactive actor denied');
$check(!$allowed($doc, [...$actor, 'id' => 'u1'], [$view, $process]), 'id mismatch still denied');
$check($allowed($doc, [...$actor, 'is_assigned_executive' => true], ['purchasing_v2.approval.executive.process']), 'ordinary Executive chamber approval unchanged');

echo "PASS V6-I04: {$checks} pure scope/decision/catalog checks\n";
