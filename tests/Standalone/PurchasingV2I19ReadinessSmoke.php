<?php

declare(strict_types=1);

require_once __DIR__.'/../../app/Support/PurchasingV2/I19ReadinessRules.php';
use App\Support\PurchasingV2\I19ReadinessRules as Rules;

$assert = static function (bool $test, string $message): void { if (!$test) throw new RuntimeException('FAIL: '.$message); };
$pass=0;
$check = static function (bool $test, string $message) use ($assert,&$pass): void { $assert($test,$message);$pass++; };
$check(Rules::money('24500')==='24500.00','nominal 24500');
$check(Rules::money('024500.5')==='24500.50','normalisasi desimal');
$check(Rules::money('500')==='500.00','selisih 500');
$check(Rules::money('0000.00')==='0.00','nol');
$check(Rules::money('99999999999999999999.99')==='99999999999999999999.99','20-digit decimal tanpa int overflow');
$check(Rules::money('24500.999')===null,'larangan pembulatan tersembunyi');
$check(Rules::money('-500')===null,'nilai nominal negatif ditolak');
$check(Rules::money('24,500')===null,'format input tidak ambigu');
$check(count(Rules::MIGRATIONS)===13,'13 migrasi dari I02-I16');
$check(count(Rules::TABLE_COLUMNS)>=25,'minimal 25 tabel sidecar');
$check(Rules::uniqueIndexMatches(['request_id','idempotency_key'],['request_id','idempotency_key']),'indeks idempotency');
$check(!Rules::uniqueIndexMatches(['idempotency_key'],['request_id','idempotency_key']),'indeks unik harus tepat');
$base=['mode'=>'PENGAJUAN','status'=>'SETTLED','lock_version'=>5,'company_code'=>'BKJB'];
$facts=['last_event'=>['sequence_no'=>5,'to_status'=>'SETTLED'],
    'po'=>['estimated_total'=>'24500.00','company_code'=>'BKJB'],
    'ap'=>['provisional_amount'=>'24500.00','company_code'=>'BKJB','status'=>'ADVANCE_CLOSED'],
    'release'=>['amount'=>'24500.00','company_code'=>'BKJB'],
    'realization'=>['actual_total'=>'24500.00','classification'=>'SESUAI','company_code'=>'BKJB'],
    'gr'=>['actual_total'=>'24500.00','company_code'=>'BKJB'],
    'settlement'=>['status'=>'POSTED'],
    'final_review'=>['status'=>'APPROVED'],'tax_review'=>['status'=>'APPROVED']];
$check(Rules::evaluate($base,$facts)===[],'skenario sesuai settled');
$changed=$facts; $changed['tax_review']['status']='REJECTED';
$check(in_array('TAX_APPROVAL_EVIDENCE_MISSING',Rules::evaluate($base,$changed),true),'GR butuh approval pajak');
$changed=$facts; $changed['ap']['status']='PROVISIONAL_UNPAID';
$check(in_array('SETTLED_AP_NOT_CLOSED',Rules::evaluate($base,$changed),true),'AP wajib ditutup saat settled');
$changed=$facts; $changed['release']['amount']='25000.00';
$check(in_array('PO_RELEASE_AMOUNT_MISMATCH',Rules::evaluate($base,$changed),true),'selisih release Rp500 terdeteksi');
$changed=$facts; $changed['gr']['actual_total']='25000.00';
$check(in_array('GR_REALIZATION_AMOUNT_MISMATCH',Rules::evaluate($base,$changed),true),'GR aktual mismatch');
$changed=$facts; $changed['po']['company_code']='APB';
$check(in_array('CROSS_COMPANY_po',Rules::evaluate($base,$changed),true),'cross-PT leakage');
$changed=$facts; $changed['last_event']=['sequence_no'=>4,'to_status'=>'GR_COMPLETED'];
$issues=Rules::evaluate($base,$changed);
$check(in_array('EVENT_STATUS_DRIFT',$issues,true)&&in_array('EVENT_SEQUENCE_DRIFT',$issues,true),'event invariant');
$reim=['mode'=>'REIMBURSE','status'=>'PAID','lock_version'=>1,'company_code'=>'MDMF'];
$rf=['last_event'=>['sequence_no'=>1,'to_status'=>'PAID'],'reimbursement'=>['total_paid'=>'24500.00'],
    'payout'=>['amount'=>'24500.00']];
$check(Rules::evaluate($reim,$rf)===[],'reimburse paid tidak PO');
$changed=$rf; $changed['po']=$facts['po'];
$check(in_array('REIMBURSE_CROSS_FLOW_po',Rules::evaluate($reim,$changed),true),'reimburse dilarang PO');
$changed=$rf; unset($changed['payout']);
$check(in_array('REIMBURSE_PAID_WITHOUT_PAYOUT',Rules::evaluate($reim,$changed),true),'paid tanpa bukti payout');
$changed=$rf; $changed['payout']['amount']='25000.00';
$check(in_array('REIMBURSE_PAYOUT_AMOUNT_MISMATCH',Rules::evaluate($reim,$changed),true),'reimburse mismatch Rp500');
echo "Purchasing V2 I19 readiness smoke PASS: {$pass} assertions\n";
