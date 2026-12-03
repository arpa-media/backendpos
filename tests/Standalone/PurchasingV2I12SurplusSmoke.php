<?php

declare(strict_types=1);

require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2ShortfallContract.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2SurplusContract.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2StateMachine.php';

use App\Domain\PurchasingV2\FundRequestV2SurplusContract as C;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as M;

function check12(bool $ok,string $name): void {if (!$ok) throw new RuntimeException($name);}
function deny12(callable $fn):void {try{$fn();}catch(DomainException){return;} throw new RuntimeException('Expected deny');}
check12(C::surplus('25000','24500','500','LEBIH')==='500.00','500 rupiah surplus');
check12(C::surplus('24500','24499.50','0.50','LEBIH')==='0.50','sen IDR precision');
check12(C::surplus('999999999999999999.99','999999999999999998.00','1.99','LEBIH')==='1.99','max decimal precision');
check12(C::matchingAmount('500.00','0500')==='500.00','no rounding');
check12(C::statementRef(' trf-1000 ')==='TRF-1000','reference normalizing');
check12(C::permission('PROPOSE')==='CLASSIFY_SURPLUS','reviewer permission');
check12(C::permission('DECIDE')==='APPROVE_RETURN','approver permission');
check12(C::permission('UPLOAD')==='REALIZATION_CONFIRM','requester permission');
check12(C::permission('VERIFY')==='VERIFY_RETURN','verify permission');
check12(C::permission('CORRECT')==='RETURN_CORRECTION','correction permission');
C::stage('PROPOSE','REALIZATION_SUBMITTED','LEBIH','PENGAJUAN','PURCHASE');
C::stage('DECIDE','SURPLUS_RETURN_PENDING','LEBIH','PENGAJUAN','TRANSPORT_ACCOMMODATION');
C::stage('UPLOAD','SURPLUS_RETURN_VERIFICATION','LEBIH','PENGAJUAN','RESEARCH_TRAINING');
C::stage('VERIFY','SURPLUS_RETURN_VERIFICATION','LEBIH','PENGAJUAN','PURCHASE');
C::stage('CORRECT','SURPLUS_RETURN_VERIFICATION','LEBIH','PENGAJUAN','PURCHASE');
check12(M::next('REALIZATION_SUBMITTED','CLASSIFY_SURPLUS','PURCHASE','PENGAJUAN')==='SURPLUS_RETURN_PENDING','review transition');
check12(M::next('SURPLUS_RETURN_PENDING','APPROVE_RETURN','PURCHASE','PENGAJUAN')==='SURPLUS_RETURN_VERIFICATION','approval transition');
check12(M::next('SURPLUS_RETURN_PENDING','RETURN_REJECT','PURCHASE','PENGAJUAN')==='REALIZATION_SUBMITTED','reject transition');
check12(M::next('SURPLUS_RETURN_VERIFICATION','VERIFY_RETURN','PURCHASE','PENGAJUAN')==='FINAL_REVIEW','verify transition');
// Proof upload and correction are append-only evidence events; they MUST NOT skip Finance verification.
deny12(fn()=>M::next('SURPLUS_RETURN_VERIFICATION','SURPLUS_UPLOAD_PROOF','PURCHASE','PENGAJUAN'));
deny12(fn()=>C::surplus('24500','25000','500','LEBIH'));
deny12(fn()=>C::surplus('25000','24500','501','LEBIH'));
deny12(fn()=>C::surplus('25000','25000','0','LEBIH'));
deny12(fn()=>C::surplus('25000','24500','500','KURANG'));
deny12(fn()=>C::matchingAmount('500','499.99'));
deny12(fn()=>C::matchingAmount('500','501'));
deny12(fn()=>C::matchingAmount('0','0'));
deny12(fn()=>C::note('ok',true));
deny12(fn()=>C::stage('UPLOAD','SURPLUS_RETURN_PENDING','LEBIH','PENGAJUAN','PURCHASE'));
deny12(fn()=>C::stage('PROPOSE','REALIZATION_SUBMITTED','LEBIH','REIMBURSE','PURCHASE'));
deny12(fn()=>C::stage('PROPOSE','REALIZATION_SUBMITTED','LEBIH','PENGAJUAN','SERVICE'));
echo "PurchasingV2I12SurplusSmoke PASS\n";
