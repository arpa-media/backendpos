<?php
/** Standalone pure-policy smoke test: php backend/tests/Unit/PurchasingV2/V6I01ExecutiveScopeSmoke.php */
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root.'/app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';
require_once $root.'/app/Services/PurchasingV2/FundRequestV2V4I01Hf01Scope.php';
require_once $root.'/app/Domain/PurchasingV2/FundRequestV2V6I01ExecutiveScopePolicy.php';
require_once $root.'/app/Domain/PurchasingV2/FundRequestV2DecisionPolicy.php';

use App\Domain\PurchasingV2\FundRequestV2V6I01ExecutiveScopePolicy as Scope;
use App\Domain\PurchasingV2\FundRequestV2DecisionPolicy as Decision;

$count = 0;
$assert = static function (bool $actual, bool $expected, string $name) use (&$count): void {
    ++$count;
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: {$name} (expected ".($expected ? 'ALLOW' : 'DENY').")\n");
        exit(1);
    }
};
$hr = ['role' => 'EXECUTIVE', 'level' => 'HR'];
$ops = ['role' => 'EXECUTIVE', 'level' => 'OPERASIONAL'];
$warehouse = ['role' => 'EXECUTIVE', 'level' => 'WAREHOUSE'];
$assigned = ['company_codes' => ['BKJB'], 'outlet_ids_by_company' => ['BKJB' => ['outlet-01']]];
$permit = static fn ($identity, $scope, $pt, $ch, $type = 'COMPANY', $outlet = null): bool =>
    Scope::permits($identity, $scope, $pt, $ch, $type, $outlet);
$assert($permit($hr, $assigned, 'BKJB', 'HUMAN_RESOURCE'), true, 'Executive/HR may read HR BKJB');
$assert($permit($hr, $assigned, 'MDMF', 'HUMAN_RESOURCE'), false, 'Deny unassigned PT');
$assert($permit($hr, $assigned, 'APB', 'HUMAN_RESOURCE'), false, 'Deny warehouse PT');
$assert($permit($hr, $assigned, 'BKJB', 'FINANCE'), false, 'Deny another chamber');
$assert($permit($hr, $assigned, 'BKJB', 'OPERASIONAL'), false, 'Deny operational scope');
$assert($permit($hr, $assigned, 'BKJB', 'HUMAN_RESOURCE', 'OUTLET', 'outlet-01'), false, 'Non-operational outlet request invalid');
$assert($permit(['role'=>'HR','level'=>'EXECUTIVE'], $assigned, 'BKJB','HUMAN_RESOURCE'), false, 'Wrong role');
$assert($permit(['role'=>'ADMIN','level'=>'DEFAULT'], $assigned, 'BKJB','HUMAN_RESOURCE'), false, 'Admin is not primary Executive');
$assert($permit(['role'=>'EXECUTIVE','level'=>'DEFAULT'], $assigned, 'BKJB','HUMAN_RESOURCE'), false, 'Default is not HR');
$assert($permit($hr, ['company_codes'=>[]], 'BKJB','HUMAN_RESOURCE'), false, 'No PT no grant');
$assert($permit($ops, $assigned, 'BKJB', 'OPERASIONAL', 'OUTLET', 'outlet-01'), true, 'Allowed operational outlet');
$assert($permit($ops, $assigned, 'BKJB', 'OPERASIONAL', 'OUTLET', 'outlet-02'), false, 'Deny other outlet');
$assert($permit($ops, ['company_codes' => ['BKJB']], 'BKJB', 'OPERASIONAL', 'OUTLET', 'outlet-01'), false, 'Company-only does not grant all outlets');
$assert($permit($warehouse, ['company_codes'=>['APB']], 'APB', 'WAREHOUSE'), true, 'Warehouse APB');
$assert($permit($warehouse, $assigned, 'BKJB', 'WAREHOUSE'), false, 'Warehouse BKJB denied');
$assert($permit(['role'=>'EXECUTIVE','level'=>'HUMAN RESOURCES'], $assigned, 'BKJB', 'HUMAN_RESOURCE'), true, 'HR alias');
$assert($permit($hr, $assigned, 'BKJB', 'NOT_A_CHAMBER'), false, 'Unknown chamber');
$assert($permit($hr, $assigned, 'BKJB', 'HUMAN_RESOURCE', 'COMPANY', 'outlet-01'), false, 'Company cannot carry outlet');

$doc = ['requester_user_id' => 'requester', 'company_code' => 'BKJB', 'source_chamber' => 'HUMAN_RESOURCE', 'category_code' => 'PURCHASE'];
$actor = ['id' => 'approver', 'active' => true, 'company_code' => 'BKJB', 'company_member' => true, 'is_assigned_executive' => true];
$grant = ['purchasing_v2.approval.executive.process'];
$canDecide = static function ($doc, $actor, $grants): bool {
    try { Decision::assertAllowed($doc, $actor, 'EXECUTIVE_APPROVE', $grants); return true; }
    catch (DomainException) { return false; }
};
$assert($canDecide($doc, $actor, $grant), true, 'Decision grants permitted Executive');
$assert($canDecide($doc, $actor, []), false, 'Decision requires effective process grant');
$assert($canDecide($doc, [...$actor, 'id'=>'requester'], $grant), false, 'No self approval');
$assert($canDecide($doc, [...$actor, 'company_member'=>false], $grant), false, 'PT membership mandatory');
$assert($canDecide($doc, [...$actor, 'is_assigned_executive'=>false], $grant), false, 'No executive candidate flag');
$assert($canDecide($doc, [...$actor, 'company_code'=>'MDMF'], $grant), false, 'No cross PT approval');

echo "PASS: {$count} V6-I01 pure scope/decision assertions.\n";
