<?php

declare(strict_types=1);

use App\Domain\PurchasingV2\FundRequestV2GaContract as Ga;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Domain\PurchasingV2\FundRequestV2ShortfallContract as Shortfall;
use App\Domain\PurchasingV2\FundRequestV2SurplusContract as Surplus;
use App\Domain\PurchasingV2\FundRequestV2TaxContract as Tax;

// This standalone smoke test explicitly models enabling GA delegation; older tests
// run in isolated PHP processes and verify Asset/Service stay disabled by default.
if (!function_exists('config')) { function config($key) {
    return $key === 'purchasing_v2_i15.ga_delegated_realization_enabled' ? true : null;
} }

require_once __DIR__.'/../../app/Support/PurchasingV2/FundRequestV2Estimate.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2GaContract.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2StateMachine.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2ShortfallContract.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2SurplusContract.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2TaxContract.php';

$assert=static function(bool $okay,string $label):void {if(!$okay)throw new RuntimeException('FAIL I15: '.$label);};
$reject=static function(callable $f,string $label)use($assert):void {
    $threw=false;try{$f();}catch(DomainException|InvalidArgumentException){$threw=true;}
    $assert($threw,$label);
};
$assert(Ga::eligible('PENGAJUAN','ASSET') && Ga::eligible('PENGAJUAN','SERVICE'),'GA categories');
$assert(!Ga::eligible('PENGAJUAN','PURCHASE') && !Ga::eligible('REIMBURSE','ASSET'),'No auto delegation');
$items=[(object)['id'=>'ITEM-A','line_no'=>1,'item_name'=>'Servis Peralatan','qty'=>'2.5000','uom'=>'UNIT'],
    (object)['id'=>'ITEM-B','line_no'=>2,'item_name'=>'Sparepart','qty'=>'1.0000','uom'=>'PCS']];
$priced=Ga::pricedItems([
    ['request_item_id'=>'ITEM-A','estimated_unit_price'=>'24500.00'],
    ['request_item_id'=>'ITEM-B','estimated_unit_price'=>'500.00'],
],$items);
$assert($priced['total']==='61750.00','Exact decimal 2.5 x 24500 + 500');
$assert($priced['items'][0]['estimated_total']==='61250.00','No rounding');
$reject(fn()=>Ga::pricedItems([['request_item_id'=>'ITEM-A','estimated_unit_price'=>'24500.00']],$items),'All items required');
$reject(fn()=>Ga::pricedItems([
    ['request_item_id'=>'ITEM-A','estimated_unit_price'=>'24500.00'],
    ['request_item_id'=>'ITEM-A','estimated_unit_price'=>'500.00'],
],$items),'Duplicate line');
$reject(fn()=>Ga::pricedItems([
    ['request_item_id'=>'ITEM-A','estimated_unit_price'=>'24500.00'],
    ['request_item_id'=>'ITEM-B','estimated_unit_price'=>'500.005'],
],$items),'Invalid currency precision');
$vendor=Ga::vendor('Vendor Service','Garansi sparepart',12,'Biaya termasuk pengerjaan');
$assert($vendor['warranty_months']===12,'Warranty snapshot');
$reject(fn()=>Ga::vendor('X','',241,''),'Warranty upper bound');
$reject(fn()=>Ga::vendor('','',0,''),'Vendor must exist');
$assert(Machine::next('EXECUTIVE_APPROVED','ROUTE_TO_GA','ASSET','PENGAJUAN')==='GA_REVIEW','GA routing');
$assert(Machine::next('GA_REVIEW','GA_SUBMIT','SERVICE','PENGAJUAN')==='FINANCE_REVIEW','Submit to Finance');
$assert(Machine::next('GA_REVIEW','GA_RETURN','ASSET','PENGAJUAN')==='REVISION_REQUIRED','Return to requester');
$assert(Machine::next('REVISION_REQUIRED','REVISE_REQUEST','SERVICE','PENGAJUAN')==='DRAFT','Requester revision');
$reject(fn()=>Machine::next('GA_REVIEW','GA_SUBMIT','PURCHASE','PENGAJUAN'),'Non-GA cannot submit');
Shortfall::assertStage('CONFIRM','SHORTFALL_RELEASED','KURANG','PENGAJUAN','ASSET');
Surplus::stage('UPLOAD','SURPLUS_RETURN_VERIFICATION','LEBIH','PENGAJUAN','SERVICE');
Tax::assertStage('FINAL_REVIEW','PENGAJUAN','ASSET');
$reject(fn()=>Tax::assertStage('FINAL_REVIEW','REIMBURSE','ASSET'),'Reimburse blocked');
echo "PASS I15 GA Contract: vendor, ticket workflow, precise costs, delegated categories, shortfall, surplus, tax\n";
