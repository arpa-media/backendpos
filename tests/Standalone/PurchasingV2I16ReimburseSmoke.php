<?php

declare(strict_types=1);

require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2ReimburseContract.php';
use App\Domain\PurchasingV2\FundRequestV2ReimburseContract as R;

function eq(mixed $actual,mixed $expected,string $message):void {
    if($actual!==$expected) throw new RuntimeException("I16 test FAIL {$message}: ".var_export($actual,true));
}
function invalid(callable $callback,string $label):void {
    try{$callback();}catch(DomainException){return;}
    throw new RuntimeException("I16 expected rejection: {$label}");
}
eq(R::cents('24500'),'24500'=== 'none' ? 0 : 2450000,'24500 cents');
eq(R::money(R::cents('24500')),'24500.00','no 500 rounding');
eq(R::money(R::cents('0.50')),'0.50','cent accurate');
$normalized=R::lines([['item_name'=>'Green Tea Latte','qty'=>'2.5','uom'=>'pcs','paid_unit_price'=>'24500.00']]);
eq($normalized['total'],'61250.00','2.5 x 24500 exact');
eq(R::next('DRAFT','SUBMIT','PURCHASE'),'SUBMITTED','submit');
eq(R::next('SUBMITTED','EXECUTIVE_APPROVE','PURCHASE'),'EXECUTIVE_APPROVED','executive');
eq(R::next('EXECUTIVE_APPROVED','ROUTE_TO_GA','ASSET'),'GA_REVIEW','asset GA');
eq(R::next('EXECUTIVE_APPROVED','ROUTE_TO_FINANCE','PURCHASE'),'FINANCE_REVIEW','normal finance');
eq(R::next('FINANCE_REVIEW','REVIEWER_APPROVE','PURCHASE'),'FINANCE_APPROVAL','reviewer');
eq(R::next('FINANCE_APPROVAL','APPROVER_APPROVE','PURCHASE'),'APPROVED_FOR_PAYMENT','approver');
eq(R::next('APPROVED_FOR_PAYMENT','RECORD_RELEASE','PURCHASE'),'PAID','bank evidence recorded');
invalid(fn()=>R::next('EXECUTIVE_APPROVED','ROUTE_TO_FINANCE','ASSET'),'GA bypass blocked');
invalid(fn()=>R::next('DRAFT','RECORD_RELEASE','PURCHASE'),'payout without approvals');
invalid(fn()=>R::next('PAID','SUBMIT','PURCHASE'),'paid immutable');
invalid(fn()=>R::cents('24500.999'),'three decimals');
invalid(fn()=>R::cents('0.00'),'zero disallowed');
invalid(fn()=>R::lines([]),'empty claim');
invalid(fn()=>R::lines([['item_name'=>'X','qty'=>'1','uom'=>'pcs','paid_unit_price'=>'10']]),'invalid title');
echo "I16 REIMBURSE CONTRACT SMOKE PASS\n";
