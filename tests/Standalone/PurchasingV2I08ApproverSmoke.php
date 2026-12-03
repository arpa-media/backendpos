<?php

declare(strict_types=1);

require_once __DIR__.'/../../app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';
require_once __DIR__.'/../../app/Support/PurchasingV2/FundRequestV2Estimate.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2DecisionPolicy.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2StateMachine.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2OrderContract.php';
require_once __DIR__.'/../../app/Support/PurchasingV2/FundRequestV2PoPdf.php';

use App\Domain\PurchasingV2\FundRequestV2DecisionPolicy as Policy;
use App\Domain\PurchasingV2\FundRequestV2OrderContract as Contract;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Support\PurchasingV2\FundRequestV2PoPdf;

function must(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);}
function denied(callable $callback,string $message):void {
    try {$callback();} catch (DomainException) {return;}
    throw new RuntimeException('Expected DENIED: '.$message);
}
$doc = ['requester_user_id'=>'01KP0000000000000000000001','company_code'=>'BKJB',
    'source_chamber'=>'OPERASIONAL','category_code'=>'PURCHASE'];
$actor=['id'=>'01KP0000000000000000000003','active'=>true,
    'company_code'=>'BKJB','company_member'=>true,'is_finance_approver'=>true];
$grants=['purchasing_v2.approval.finance_approver.process'];
Policy::assertAllowed($doc,$actor,'APPROVER_APPROVE',$grants,['01KP0000000000000000000002']);
Policy::assertAllowed($doc,$actor,'APPROVER_REJECT',$grants,['01KP0000000000000000000002']);
denied(fn()=>Policy::assertAllowed($doc,$actor,'APPROVER_APPROVE',[]),'grant');
denied(fn()=>Policy::assertAllowed($doc,[...$actor,'company_code'=>'APB'],'APPROVER_APPROVE',$grants),'PT');
denied(fn()=>Policy::assertAllowed($doc,[...$actor,'is_finance_approver'=>false],'APPROVER_APPROVE',$grants),'role');
denied(fn()=>Policy::assertAllowed($doc,[...$actor,'id'=>$doc['requester_user_id']],'APPROVER_APPROVE',$grants),'self approval');
denied(fn()=>Policy::assertAllowed($doc,$actor,'APPROVER_APPROVE',$grants,[$actor['id']]),'reviewer cannot approve');
$lines=[
    (object)['line_no'=>1,'item_name'=>'Green Tea Latte','qty'=>'2.5000','uom'=>'PAX','estimated_unit_price'=>'24500.00','estimated_total'=>'61250.00','notes'=>null],
    (object)['line_no'=>2,'item_name'=>'Second item','qty'=>'1.0000','uom'=>'PAX','estimated_unit_price'=>'15000.00','estimated_total'=>'15000.00','notes'=>''],
];
$snap=Contract::snapshot($lines);
must($snap['total']==='76250.00','exact sum IDR');
must($snap['lines'][0]['line_total']==='61250.00','exact unit calculation');
must(Contract::money('00061250.0')==='61250.00','money normalization');
denied(fn()=>Contract::snapshot([(object)[...((array)$lines[0]),'estimated_total'=>'62000.00']]),'tampered total');
denied(fn()=>Contract::snapshot([(object)[...((array)$lines[0]),'estimated_total'=>null]]),'missing GA estimate');
denied(fn()=>Contract::snapshot([$lines[0], $lines[0]]),'duplicate line');
$review=(object)['id'=>'01KP0000000000000000000004','request_id'=>'01KP0000000000000000000005',
    'decision'=>'APPROVE','approval_task_id'=>'01KP0000000000000000000006',
    'funding_treasury_account_id'=>'01KP0000000000000000000007',
    'needed_on'=>'2026-11-10','estimated_payment_on'=>'2026-11-08',
    'funding_account_snapshot'=>json_encode(['id'=>'01KP0000000000000000000007',
        'company_code'=>'BKJB','finance_coa_id'=>'01KP0000000000000000000008'])];
$task=(object)['metadata'=>['review_id'=>$review->id,'company_code'=>'BKJB']];
Contract::assertReviewerSnapshot($review,$task,$review->request_id,'BKJB');
denied(fn()=>Contract::assertReviewerSnapshot($review,$task,$review->request_id,'APB'),'review wrong company');
denied(fn()=>Contract::assertReviewerSnapshot($review,(object)['metadata'=>['review_id'=>'WRONG','company_code'=>'BKJB']],$review->request_id,'BKJB'),'stale review');
must(Machine::next('FINANCE_APPROVAL','APPROVER_APPROVE','PURCHASE','PENGAJUAN')==='PO_ISSUED','approved to PO');
must(Machine::next('FINANCE_APPROVAL','APPROVER_REJECT','PURCHASE','PENGAJUAN')==='REJECTED_BY_APPROVER','reject status');
must(Machine::next('REJECTED_BY_APPROVER','REVIEWER_REWORK','PURCHASE','PENGAJUAN')==='FINANCE_REVIEW','reviewer rework');
denied(fn()=>Machine::next('FINANCE_REVIEW','APPROVER_APPROVE','PURCHASE','PENGAJUAN'),'skip review');
$order=(object)['order_number'=>'PO-V2-20261031-00001','issued_at'=>'2026-10-31 19:25:00',
    'company_code'=>'BKJB','source_chamber'=>'OPERASIONAL','category_code'=>'PURCHASE','status'=>'ISSUED',
    'estimated_total'=>$snap['total'],'item_snapshot'=>json_encode($snap['lines']),
    'review_snapshot'=>json_encode(['request_number'=>'PR-V2-X','funding_account'=>['name'=>'Bank','finance_coa_code'=>'1-10002'],
        'needed_on'=>'2026-11-10','estimated_payment_on'=>'2026-11-08'])];
$pdf=(new FundRequestV2PoPdf())->render($order);
must(str_starts_with($pdf,'%PDF-1.4'),'PO PDF');
must(str_contains($pdf,'%%EOF'),'PO PDF trailer');
$service=file_get_contents(__DIR__.'/../../app/Services/PurchasingV2/FundRequestV2FinanceApproverService.php');
must(str_contains($service,'lockForUpdate()'),'atomic approval');
must(str_contains($service,"'gl_posting_status'=>'NOT_POSTED'"),'GL stays off');
must(!str_contains($service,'finance_journal_entries') && !str_contains($service,'pur_purchase_orders'), 'no legacy DML');
echo "PASS I08: policy, exact money, snapshot, state, A4 PO PDF, no-GL contract\n";
