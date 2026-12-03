<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php';
require_once __DIR__ . '/../app/Domain/PurchasingV2/FundRequestV2V7I03ScopePolicy.php';

use App\Domain\PurchasingV2\FundRequestV2V7I03ScopePolicy as S;
use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as E;

$n = 0;
$expect = function (bool $actual, bool $expected, string $case) use (&$n): void {
    $n++;
    if ($actual !== $expected) throw new RuntimeException('FAIL ' . $case);
};
$scope = ['company_codes' => ['BKJB','MDMF'], 'outlet_ids_by_company' => ['BKJB'=>['101'], 'MDMF'=>['102']]];
$exec = static fn ($level): array => ['active'=>true,'role'=>'EXECUTIVE','level'=>$level];
foreach (E::CHAMBER_LEVEL as $chamber => $level) {
    $identity = $exec($level);
    $company = $chamber === 'WAREHOUSE' ? 'APB' : 'BKJB';
    $companyScope = $company === 'APB'
        ? ['company_codes'=>['APB'], 'outlet_ids_by_company'=>[]] : $scope;
    $expect(S::executiveForChamber($identity,$chamber),true,'exec level '.$chamber);
    $expect(S::permits($identity,$companyScope,$company,$chamber),true,'company '.$chamber);
    $expect(S::permits($identity,$companyScope,'INVALID',$chamber),false,'unknown company '.$chamber);
    $expect(S::permits($identity,[],$company,$chamber),false,'no company assignment '.$chamber);
    $expect(S::executiveForChamber($exec('DEFAULT'),$chamber),false,'no default exec '.$chamber);
}
$expect(S::executiveForChamber($exec('BRAND'),'GENERAL_AFFAIR'),false,'BRAND cannot approve GA');
$expect(S::executiveForChamber($exec('GA'),'BRAND'),false,'GA cannot approve BRAND');
$expect(S::executiveForChamber($exec('GA'),'GENERAL_AFFAIR'),true,'GA approves GA');
$expect(S::permits($exec('OPERASIONAL'),$scope,'BKJB','OPERASIONAL','OUTLET','101'),true,'own outlet');
$expect(S::permits($exec('OPERASIONAL'),$scope,'BKJB','OPERASIONAL','OUTLET','102'),false,'other outlet');
$expect(S::permits($exec('OPERASIONAL'),$scope,'BKJB','HUMAN_RESOURCE','OUTLET','101'),false,'nonoperation outlet');
$expect(S::permits($exec('OPERASIONAL'),$scope,'BKJB','OPERASIONAL','COMPANY','101'),false,'company cannot include outlet');
$expect(S::permits($exec('WAREHOUSE'),$scope,'BKJB','WAREHOUSE'),false,'warehouse APB only');
$expect(S::administrator(['active'=>true,'role'=>'ADMIN','level'=>'DEFAULT']),true,'admin default');
foreach (['OTHER','EXECUTIVE','FINANCE'] as $role) {
    $expect(S::administrator(['active'=>true,'role'=>$role,'level'=>'DEFAULT']),false,'not admin '.$role);
}
$expect(S::administrator(['active'=>false,'role'=>'ADMIN','level'=>'DEFAULT']),false,'inactive admin');
$expect(S::permits(['active'=>false,'role'=>'EXECUTIVE','level'=>'GA'],$scope,'BKJB','GENERAL_AFFAIR'),false,'inactive denies');
$expect(S::permits($exec('GA'),['company_codes'=>['BKJB']],'MDMF','GENERAL_AFFAIR'),false,'company deny');
$expect(S::permits($exec('GA'),$scope,'APB','GENERAL_AFFAIR'),false,'APB not assigned');
echo "ERP V7 I03 scope smoke PASS ($n assertions)\n";
