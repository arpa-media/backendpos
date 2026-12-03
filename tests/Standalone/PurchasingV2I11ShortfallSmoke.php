<?php

declare(strict_types=1);

require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2ShortfallContract.php';
require_once __DIR__.'/../../app/Domain/PurchasingV2/FundRequestV2StateMachine.php';

use App\Domain\PurchasingV2\FundRequestV2ShortfallContract as Contract;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;

function verify(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function denied(callable $fn): void {
    try {$fn();} catch (DomainException) {return;}
    throw new RuntimeException('Expected rejection not triggered.');
}
verify(Contract::shortfall('24500.00','25000.00','500.00','KURANG')==='500.00','Rp500 precision');
verify(Contract::shortfall('24500','25000','500','KURANG')==='500.00','Integer IDR precision');
verify(Contract::shortfall('999999999999999998.00','999999999999999999.99','1.99','KURANG')==='1.99','High value precision');
verify(Contract::equal('500','0500.00'),'Canonical money equality');
verify(Contract::amount('24500.50')==='24500.50','No rounding to 25000');
verify(Contract::transferRef(' trf-1234 ')==='TRF-1234','Reference normalization');
verify(Contract::bankPermission('PROPOSE')==='CLASSIFY_SHORTFALL','Reviewer permission');
verify(Contract::bankPermission('DECIDE')==='SHORTFALL_REJECT','Approver permission');
verify(Contract::bankPermission('RELEASE')==='SHORTFALL_RELEASE','Release permission');
verify(Contract::bankPermission('CONFIRM')==='REALIZATION_CONFIRM','Requester confirmation permission');
Contract::assertStage('PROPOSE','REALIZATION_SUBMITTED','KURANG','PENGAJUAN','PURCHASE');
Contract::assertStage('DECIDE','SHORTFALL_APPROVAL','KURANG','PENGAJUAN','TRANSPORT_ACCOMMODATION');
Contract::assertStage('RELEASE','SHORTFALL_APPROVAL','KURANG','PENGAJUAN','RESEARCH_TRAINING');
Contract::assertStage('CONFIRM','SHORTFALL_RELEASED','KURANG','PENGAJUAN','PURCHASE');
denied(fn()=>Contract::shortfall('25000','24500','500','LEBIH'));
denied(fn()=>Contract::shortfall('24500','25000','501','KURANG'));
denied(fn()=>Contract::shortfall('24500','25000','0','KURANG'));
denied(fn()=>Contract::shortfall('24500','25000','500','SESUAI'));
denied(fn()=>Contract::shortfall('24500','24500','0','KURANG'));
denied(fn()=>Contract::amount('24500.001'));
denied(fn()=>Contract::transferRef('bad!'));
denied(fn()=>Contract::assertStage('PROPOSE','PO_ISSUED','KURANG','PENGAJUAN','PURCHASE'));
denied(fn()=>Contract::assertStage('PROPOSE','REALIZATION_SUBMITTED','KURANG','REIMBURSE','PURCHASE'));
denied(fn()=>Contract::assertStage('PROPOSE','REALIZATION_SUBMITTED','KURANG','PENGAJUAN','ASSET'));
denied(fn()=>Contract::assertStage('CONFIRM','SHORTFALL_APPROVAL','KURANG','PENGAJUAN','PURCHASE'));
verify(Machine::next('REALIZATION_SUBMITTED','CLASSIFY_SHORTFALL','PURCHASE','PENGAJUAN')==='SHORTFALL_APPROVAL','Propose transition');
verify(Machine::next('SHORTFALL_APPROVAL','SHORTFALL_REJECT','PURCHASE','PENGAJUAN')==='REALIZATION_SUBMITTED','Reject transition');
verify(Machine::next('SHORTFALL_APPROVAL','SHORTFALL_RELEASE','PURCHASE','PENGAJUAN')==='SHORTFALL_RELEASED','Release transition');
verify(Machine::next('SHORTFALL_RELEASED','REALIZATION_CONFIRM','PURCHASE','PENGAJUAN')==='FINAL_REVIEW','Confirm transition');
// Approver APPROVE is audit-only (same SHORTFALL_APPROVAL status); transfer is separate guarded transition.
denied(fn()=>Machine::next('SHORTFALL_APPROVAL','SHORTFALL_APPROVE','PURCHASE','PENGAJUAN'));
echo "PurchasingV2I11ShortfallSmoke PASS\n";
