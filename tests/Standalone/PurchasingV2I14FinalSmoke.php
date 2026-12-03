<?php

declare(strict_types=1);

use App\Domain\PurchasingV2\FundRequestV2FinalContract as FinalRule;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Domain\PurchasingV2\FundRequestV2TaxContract as Tax;
use App\Support\PurchasingV2\FundRequestV2GrPdf;

require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2FinalContract.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2TaxContract.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2StateMachine.php';
require_once __DIR__.'/../../app/Support/PurchasingV2/FundRequestV2GrPdf.php';

$assert=static function(bool $ok,string $name):void{if(!$ok)throw new RuntimeException('FAIL: '.$name);};
$reject=static function(callable $f,string $name)use($assert):void{
    $failed=false;try{$f();}catch(DomainException){$failed=true;}$assert($failed,$name);
};
$equal=FinalRule::reconcile('24500.00','24500.00','0.00','SESUAI',null,null);
$assert($equal['actual']==='24500.00','No rounding to 25000');
$deficit=FinalRule::reconcile('24500.00','25000.00','500.00','KURANG','500.00',null);
$assert($deficit['difference']==='500.00','Shortfall exact');
$surplus=FinalRule::reconcile('25000.00','24500.00','500.00','LEBIH',null,'500.00');
$assert($surplus['actual']==='24500.00','Surplus exact');
FinalRule::reconcile('100.25','100.26','0.01','KURANG','0.01',null);
FinalRule::assertTaxSnapshot('10000.00',1100,200,'11100.00','1100.00','200.00');
$reject(fn()=>FinalRule::assertPostingTax('200.00'),'PPh nonzero posting blocked');
FinalRule::assertLineTotal(['24500.00','500.00'],'25000.00');
$reject(fn()=>FinalRule::assertLineTotal(['24500.00','500.00'],'25001.00'),'Line mismatch');
$reject(fn()=>FinalRule::reconcile('25000.00','24500.00','500.00','LEBIH',null,'499.99'),'Refund mismatch');
$reject(fn()=>FinalRule::reconcile('25000.00','24500.00','500.00','KURANG','500.00',null),'Wrong class');
$reject(fn()=>FinalRule::assertTaxSnapshot('10000.00',1100,200,'11000.00','1100.00','200.00'),'Wrong invoice/PPN');
$assert(Machine::next('REALIZATION_SUBMITTED','CLASSIFY_EQUAL','PURCHASE','PENGAJUAN')==='FINAL_REVIEW','Equal bridge');
$assert(Machine::next('FINAL_REVIEW','FINAL_REVIEWER_APPROVE','PURCHASE','PENGAJUAN')==='FINAL_APPROVAL','Final reviewer');
$assert(Machine::next('FINAL_APPROVAL','FINAL_APPROVER_APPROVE','PURCHASE','PENGAJUAN')==='GR_COMPLETED','GR issuance');
$assert(Machine::next('GR_COMPLETED','SETTLE','PURCHASE','PENGAJUAN')==='SETTLED','Posting done');
$reject(fn()=>Machine::next('GR_COMPLETED','SETTLE','SERVICE','REIMBURSE'),'No reimbursement');
$gr=(object)[
    'financial_snapshot'=>json_encode(['po_number'=>'PO-V2-TEST','request_number'=>'PR-V2-TEST',
        'source_chamber'=>'OPERASIONAL','requester_name'=>'Requester Test','vendor_name'=>'Vendor Test',
        'lines'=>[['line_no'=>1,'name'=>'Green Tea Latte','uom'=>'PCS','qty'=>'1','amount'=>'24500.00']],
        'documents'=>[['type'=>'INVOICE','name'=>'invoice.pdf']],
        'initial_amount'=>'25000.00','shortfall_amount'=>'0.00','surplus_amount'=>'500.00',
        'dpp'=>'24500.00','ppn'=>'0.00','pph'=>'0.00','actual_total'=>'24500.00','classification'=>'LEBIH']),
    'goods_receipt_number'=>'GR-V2-TEST','company_code'=>'BKJB',
    'category_code'=>'PURCHASE','completed_at'=>'2026-10-31 21:00:00','status'=>'COMPLETED',
    'snapshot_sha256'=>str_repeat('a',64),
];
$pdf=(new FundRequestV2GrPdf())->render($gr);
$assert(str_starts_with($pdf,'%PDF-1.4')&&str_contains($pdf,'GR-V2-TEST')&&str_contains($pdf,'24500.00'),'PDF snapshot');
$assert(str_contains($pdf,'Warehouse'),'GR is NOT Warehouse movement');
if(isset($argv[1])&&$argv[1]==='--pdf')file_put_contents('/mnt/data/i14_gr_smoke.pdf',$pdf);
echo "PASS I14 final contract: precise money, tax gate, GR/settlement transitions, A4 PDF\n";
