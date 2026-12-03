<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/Support/PurchasingV2/FundRequestV2Contract.php';

use App\Support\PurchasingV2\FundRequestV2Contract as C;

$check = static function (bool $passed, string $message): void {
    if (! $passed) { throw new RuntimeException('FAIL: ' . $message); }
};
$rejects = static function (callable $fn) use ($check): void {
    try { $fn(); } catch (InvalidArgumentException) { return; }
    $check(false, 'Expected invalid scope/category to be rejected.');
};

$hr = C::resolveScope('HR', 'BKJB', ['BKJB', 'MDMF']);
$check($hr['source_chamber'] === 'HUMAN_RESOURCE', 'HR source chamber');
$check($hr['filter_chamber'] === 'OPERASIONAL', 'HR special filter');
$check($hr['approval_chamber'] === 'HUMAN_RESOURCE', 'HR approval remains HR');
$check($hr['company_locked'] === true, 'HR company locked');
$ops = C::resolveScope('OPERASIONAL', 'BKJB', ['BKJB', 'MDMF'], 'OUTLET', 'MDMF', 'outlet-1', [
    ['id' => 'outlet-1', 'company_code' => 'MDMF'],
]);
$check($ops['scope_type'] === 'OUTLET' && $ops['company_code'] === 'MDMF', 'Operational outlet');
$rejects(static fn () => C::resolveScope('HR', 'BKJB', ['BKJB'], 'OUTLET', 'BKJB', 'outlet-1'));
$rejects(static fn () => C::resolveScope('FINANCE', 'BKJB', ['BKJB', 'MDMF'], 'COMPANY', 'MDMF'));
$rejects(static fn () => C::resolveScope('OPERASIONAL', 'BKJB', ['BKJB'], 'OUTLET', 'BKJB', 'other', [
    ['id' => 'outlet-1', 'company_code' => 'BKJB'],
]));
$rejects(static fn () => C::resolveScope('OPERASIONAL', 'BKJB', ['MDMF']));
$rejects(static fn () => C::category('NOT_DEFINED'));
$check(C::category('ASSET')['ga_review_required'] === true, 'GA asset');
$check(C::category('SERVICE')['requester_estimate_required'] === false, 'GA service without estimated price');
$check(C::category('PURCHASE')['requester_estimate_required'] === true, 'Purchase estimate');
$check(count(C::CATEGORIES) === 5, 'Five categories');
$check(count(C::CHAMBERS) === 7, 'Seven chambers');

echo "PASS Purchasing V2 I01 pure contract smoke (no database, no side effects).\n";
