<?php

declare(strict_types=1);

require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2OrderContract.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2ReleaseContract.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2StateMachine.php';
require_once __DIR__.'/../../app/Support/PurchasingV2/FundRequestV2Estimate.php';

use App\Domain\PurchasingV2\FundRequestV2ReleaseContract as C;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;

function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function denied(callable $fn, string $message): void {
    try { $fn(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Expected rejection: '.$message);
}
check(C::amount('61250.00','61250')==='61250.00','PO amount normalization');
check(C::amount('24500.00','24500.00')==='24500.00','Precise amount');
denied(fn()=>C::amount('24500.00','25000'),'No roundup/repricing');
denied(fn()=>C::amount('1000','999.99'),'No partial release');
denied(fn()=>C::amount('0','0'),'No zero transfer');
check(C::date('2026-10-30','2026-10-31')==='2026-10-30','Transfer date');
denied(fn()=>C::date('2026-11-01','2026-10-31'),'No future transfer');
denied(fn()=>C::date('2026-02-30','2026-10-31'),'No invalid calendar date');
check(C::transferReference('  BCA-123  ')==='BCA-123','Trim reference');
denied(fn()=>C::transferReference('  '),'Reference required');
$review=(object)['id'=>'01REVIEW','decision'=>'APPROVE','funding_treasury_account_id'=>'01BANK'];
$snapshot=['review_id'=>'01REVIEW','funding_account'=>[
    'id'=>'01BANK','company_code'=>'BKJB','finance_coa_id'=>'01COA']];
check(C::funding($snapshot,'BKJB',$review)==='01BANK','Finance account snapshot matches');
denied(fn()=>C::funding($snapshot,'APB',$review),'Cross PT denied');
denied(fn()=>C::funding($snapshot,'BKJB',(object)[...get_object_vars($review),'funding_treasury_account_id'=>'OTHER']),'Account mismatch denied');
check(Machine::next('PO_ISSUED','RECORD_RELEASE','PURCHASE','PENGAJUAN')==='FUNDS_RELEASED','PO release transition');
check(Machine::next('PO_ISSUED','RECORD_RELEASE','ASSET','PENGAJUAN')==='FUNDS_RELEASED','GA release transition');
denied(fn()=>Machine::next('FUNDS_RELEASED','RECORD_RELEASE','PURCHASE','PENGAJUAN'),'Cannot double release');
$fp1=C::fingerprint(['request','RECORD_RELEASE','actor','24500.00','2026-10-30','REF','',str_repeat('a',64)]);
check($fp1===C::fingerprint(['request','RECORD_RELEASE','actor','24500.00','2026-10-30','REF','',str_repeat('a',64)]),'Stable fingerprint');
check($fp1!==C::fingerprint(['request','RECORD_RELEASE','actor','25000.00','2026-10-30','REF','',str_repeat('a',64)]),'Different amount, different fingerprint');
$service=file_get_contents(__DIR__.'/../../app/Services/PurchasingV2/FundRequestV2ReleaseService.php');
check(str_contains($service,"'RECORD_RELEASE'"),'Missing release auth guard');
check(str_contains($service,'lockForUpdate()'),'Missing lock');
check(str_contains($service,'pur_v2_disbursements'),'Missing disbursement persistence');
check(!str_contains($service,"DB::table('finance_journal_entries')"),'Unexpected finance GL write');
check(!str_contains($service,"DB::table('pur_v2_ap_liabilities')->update"),'Unexpected provisional AP settlement');
check(str_contains($service,'Storage::disk($disk)->delete($stored)'),'Orphan-proof cleanup missing');
echo "PASS I09: amount, immutable bank snapshot, date, state machine, fingerprint, sidecar guarantees\n";
