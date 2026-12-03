<?php

declare(strict_types=1);

// No Laravel runtime/DB needed: tests the pure decimal and user-confirmation contract.
require_once __DIR__.'/../../app/Support/PurchasingV2/FundRequestV2Estimate.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2OrderContract.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2RealizationContract.php';

use App\Domain\PurchasingV2\FundRequestV2RealizationContract as C;

function ok(bool $test,string $message): void { if (!$test) throw new RuntimeException($message); }
function deny(callable $code): void {
    try { $code(); } catch (DomainException) { return; }
    throw new RuntimeException('Expected DomainException was not raised.');
}
$master=[(object)['id'=>'A','line_no'=>1,'item_name'=>'Green Tea Latte','qty'=>'2.5000','uom'=>'pcs'],
    (object)['id'=>'B','line_no'=>2,'item_name'=>'Lainnya','qty'=>'1.0000','uom'=>'pcs']];
$lines=C::lines([['request_item_id'=>'A','actual_qty'=>'2.5000','actual_amount'=>'24500.00'],
    ['request_item_id'=>'B','actual_qty'=>'0','actual_amount'=>'0']],$master);
ok($lines['actual_total']==='24500.00','Actual 24,500 was rounded.');
ok($lines['lines'][1]['actual_qty']==='0.0000','Zero qty must remain exact.');
$equal=C::difference('24500.00','24500.00');
ok($equal['classification']==='SESUAI'&&$equal['difference']==='0.00','Equal case failed.');
$short=C::difference('24500.00','25000.00');
ok($short['classification']==='KURANG'&&$short['difference']==='500.00','Shortfall classification wrong.');
$surplus=C::difference('25000.00','24500.00');
ok($surplus['classification']==='LEBIH'&&$surplus['difference']==='500.00','Surplus classification wrong.');
$small=C::difference('0.01','0.02');
ok($small['difference']==='0.01','No floating-cent drift allowed.');
$large=C::difference('999999999999999999.99','999999999999999999.98');
ok($large['difference']==='0.01'&&$large['classification']==='LEBIH','Large decimal arithmetic failed.');
C::assertConfirmation($short,'KURANG','500.00');
deny(fn()=>C::assertConfirmation($short,'LEBIH','500'));
deny(fn()=>C::assertConfirmation($short,'KURANG','499.99'));
deny(fn()=>C::lines([['request_item_id'=>'A','actual_qty'=>'1','actual_amount'=>'20000.00'],
    ['request_item_id'=>'A','actual_qty'=>'1','actual_amount'=>'0.00']],$master));
deny(fn()=>C::lines([['request_item_id'=>'A','actual_qty'=>'1','actual_amount'=>'20000.00']],$master));
deny(fn()=>C::lines([['request_item_id'=>'A','actual_qty'=>'0','actual_amount'=>'1'],
    ['request_item_id'=>'B','actual_qty'=>'0','actual_amount'=>'0']],$master));
deny(fn()=>C::lines([['request_item_id'=>'A','actual_qty'=>'-1','actual_amount'=>'0'],
    ['request_item_id'=>'B','actual_qty'=>'0','actual_amount'=>'0']],$master));
echo "PurchasingV2I10RealizationSmoke PASS\n";
