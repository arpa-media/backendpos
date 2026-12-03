<?php

declare(strict_types=1);

require_once __DIR__ . '/../../app/Domain/PurchasingV2/FundRequestV2TaxContract.php';

use App\Domain\PurchasingV2\FundRequestV2TaxContract as Tax;

function same($expected,$actual,string $label):void {
    if ($expected!==$actual) throw new RuntimeException("{$label}: expected ".var_export($expected,true)." actual ".var_export($actual,true));
}
function throws(callable $cb,string $label):void {
    try {$cb();}catch(DomainException){return;}
    throw new RuntimeException("{$label}: seharusnya ditolak.");
}

same(['NPWP','KTP'],Tax::documents(['NPWP','KTP','NPWP']),'document dedupe');
same(['FAKTUR_PAJAK'],Tax::documents(['FAKTUR_PAJAK']),'tax invoice request');
throws(fn()=>Tax::documents(['FAKE']),'unknown type');
Tax::assertStage('REALIZATION_SUBMITTED','PENGAJUAN','PURCHASE');
Tax::assertStage('FINAL_REVIEW','PENGAJUAN','TRANSPORT_ACCOMMODATION');
throws(fn()=>Tax::assertStage('GA_REVIEW','PENGAJUAN','ASSET'),'GA stage blocked');
throws(fn()=>Tax::assertStage('FINAL_REVIEW','REIMBURSE','PURCHASE'),'reimburse blocked');
$r=Tax::numbers('24500',0,0,'24500');
same('24500.00',$r['invoice_total'],'IDR 24500 unchanged');
same('24500.00',$r['net_after_withholding'],'no rounding');
$r=Tax::numbers('10000.00',1100,200,'11100.00');
same('1100.00',$r['ppn_amount'],'11 pct');
same('200.00',$r['pph_amount'],'2 pct');
same('10900.00',$r['net_after_withholding'],'net after withholding');
$r=Tax::numbers('0.05',1000,0,'0.06');
same('0.01',$r['ppn_amount'],'half-up cent');
$r=Tax::numbers('0.04',1000,0,'0.04');
same('0.00',$r['ppn_amount'],'round down 0.4 cent');
$r=Tax::numbers('900000000000000000.00',0,0,'900000000000000000.00');
same('900000000000000000.00',$r['invoice_total'],'max 18 integer digits');
throws(fn()=>Tax::numbers('24500.00',1100,0,'24500.00'),'PPN mismatch');
throws(fn()=>Tax::numbers('24500.00',10001,0,'24500.00'),'tax rate invalid');
throws(fn()=>Tax::numbers('24,500',0,0,'24500.00'),'formatted amount forbidden');
throws(fn()=>Tax::numbers('-1.00',0,0,'0.00'),'negative forbidden');
throws(fn()=>Tax::numbers('0.0001',0,0,'0.00'),'excess fraction forbidden');
echo "PASS I13: vendor tax decimal/rounding, required documents, status, and rejection gates\n";
