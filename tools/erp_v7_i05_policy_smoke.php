<?php

declare(strict_types=1);

$base = dirname(__DIR__);
require_once $base . '/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php';
require_once $base . '/app/Domain/PurchasingV2/FundRequestV2V7I05ChamberDecisionPolicy.php';
require_once $base . '/app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';
require_once $base . '/app/Support/PurchasingV2/FundRequestV2V7I02MatrixCatalog.php';

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as Levels;
use App\Domain\PurchasingV2\FundRequestV2V7I05ChamberDecisionPolicy as Policy;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;

$count = 0;
$expect = static function (bool $condition, string $label) use (&$count): void {
    $count++;
    if (!$condition) throw new RuntimeException('FAIL ' . $count . ': ' . $label);
};
$all = ['matrix_view'=>true, 'matrix_process'=>true, 'spatie_view'=>true, 'spatie_process'=>true];
$entitlements = Catalog::chamberEntitlements();
$expect(count($entitlements) === 7, 'seven source chambers only');
$expect($entitlements['GENERAL_AFFAIR']['level'] === 'GA', 'GA hotfix respected');
foreach ($entitlements as $chamber => $menu) {
    $level = Levels::expectedExecutiveLevel($chamber);
    $expect($menu['level'] === $level, "level for {$chamber}");
    $expect(str_starts_with($menu['approval_menu'], 'pur-v2-approval-chamber-'), 'I02 menu');
    $identity = ['active' => true, 'role' => 'EXECUTIVE', 'level' => $level];
    $allowed = Policy::capabilities($identity, $chamber, $all, 'exec', 'requester');
    $expect($allowed === ['can_view'=>true,'can_process'=>true,'authority'=>'CHAMBER'], 'exec permitted '.$chamber);
    $owner = Policy::capabilities($identity, $chamber, $all, 'same', 'same');
    $expect(!$owner['can_view'] && !$owner['can_process'], 'self deny '.$chamber);
    foreach (['matrix_view','spatie_view','matrix_process','spatie_process'] as $missing) {
        $denied = $all; $denied[$missing] = false;
        $result = Policy::capabilities($identity, $chamber, $denied, 'exec', 'requester');
        $expect(!$result['can_process'], 'deny missing grant '. $missing . ' '.$chamber);
        $expect($result['can_view'] === !in_array($missing, ['matrix_view','spatie_view'],true), 'view distinct '.$chamber);
    }
    foreach (array_keys($entitlements) as $other) {
        if ($chamber === $other) continue;
        $r = Policy::capabilities($identity, $other, $all, 'exec','requester');
        $expect(!$r['can_view'] && !$r['can_process'], 'cross chamber deny '.$chamber.'→'.$other);
    }
    $admin = Policy::capabilities(['active'=>true,'role'=>'ADMIN','level'=>'DEFAULT'], $chamber,
        $all, 'admin', 'requester');
    $expect($admin['can_view'] && $admin['can_process'] && $admin['authority']==='ADMIN_DEFAULT_OVERRIDE', 'admin only with grant '.$chamber);
    $adminOwner = Policy::capabilities(['active'=>true,'role'=>'ADMIN','level'=>'DEFAULT'], $chamber,
        $all, 'requester', 'requester');
    $expect(!$adminOwner['can_process'], 'admin self denied '.$chamber);
    foreach ([['ADMIN','ALL'],['ADMIN','GA'],['EXECUTIVE','DEFAULT'],['HR','HR'],['EXECUTIVE','ALL']] as [$role,$otherLevel]) {
        $result = Policy::capabilities(['active'=>true,'role'=>$role,'level'=>$otherLevel],$chamber,$all,'u1','u2');
        $expect(!$result['can_view']&&!$result['can_process'], 'wrong privileged identity '.$chamber);
    }
    $inactive = Policy::capabilities(['active'=>false,'role'=>'EXECUTIVE','level'=>$level],$chamber,$all,'u1','u2');
    $expect(!$inactive['can_view'], 'inactive deny');
}
$expect(!Policy::capabilities(['active'=>true,'role'=>'EXECUTIVE','level'=>'BRAND'],'GENERAL_AFFAIR',$all,'u1','u2')['can_process'], 'GA must not be Brand');
$expect(Policy::capabilities(['active'=>true,'role'=>'EXECUTIVE','level'=>'GA'],'GENERAL_AFFAIR',$all,'u1','u2')['can_process'], 'GA is GA');
$expect(!Policy::capabilities(['active'=>true,'role'=>'EXECUTIVE','level'=>'GA'],'BRAND',$all,'u1','u2')['can_view'], 'GA cannot view Brand');
$expect(!Policy::capabilities(['active'=>true,'role'=>'EXECUTIVE','level'=>'FINANCE'],'LEGACY_PR',$all,'u1','u2')['can_view'], 'no legacy PR');
$expect(!Policy::capabilities(['active'=>true,'role'=>'ADMIN','level'=>'DEFAULT'],'BRAND',$all,'','u2')['can_view'], 'empty actor denied');
echo "ERP V7 I05 pure approval policy smoke PASS: {$count} checks\n";
