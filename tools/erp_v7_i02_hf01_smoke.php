<?php

declare(strict_types=1);

/** Standalone HF01 regression, no Laravel vendor/DB needed. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
$base = dirname(__DIR__);
require_once $base . '/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php';
require_once $base . '/app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';
require_once $base . '/app/Support/PurchasingV2/FundRequestV2V7I02MatrixCatalog.php';
use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as Policy;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;

$checks = 0;
$assert = static function (bool $ok, string $label) use (&$checks): void {
    ++$checks;
    if (!$ok) { fwrite(STDERR, "FAIL: $label (#$checks)\n"); exit(1); }
};
$grant = ['matrix_view'=>true, 'matrix_process'=>true, 'spatie_view'=>true, 'spatie_process'=>true];
$identity = static fn (string $level): array => ['role'=>'EXECUTIVE', 'level'=>$level, 'active'=>true];
$entitlements = Catalog::chamberEntitlements();
$assert(count($entitlements) === 7, 'exactly seven chambers');
$assert(Policy::expectedExecutiveLevel('GENERAL_AFFAIR') === 'GA', 'policy GA -> GA');
$assert($entitlements['GENERAL_AFFAIR']['level'] === 'GA', 'catalog GA -> GA');
$assert(Policy::expectedExecutiveLevel('BRAND') === 'BRAND', 'Brand mapping unchanged');
$assert($entitlements['BRAND']['level'] === 'BRAND', 'Brand catalog unchanged');
foreach (['GA','GENERAL_AFFAIR'] as $level) {
    $assert(Policy::permits($identity($level), 'GENERAL_AFFAIR', $grant, true, 'executor', 'requester'), "GA accepts explicit level $level");
    $assert(!Policy::permits($identity($level), 'BRAND', $grant, true, 'executor', 'requester'), "GA cannot approve Brand $level");
}
foreach (['BRAND','HR','FINANCE','OPERASIONAL','PURCHASING','WAREHOUSE','DEFAULT','ALL','EXECUTIVE',''] as $level) {
    $assert(!Policy::permits($identity($level), 'GENERAL_AFFAIR', $grant, true, 'executor', 'requester'), "wrong level $level rejected");
}
$assert(Policy::permits($identity('BRAND'), 'BRAND', $grant, true, 'executor','requester'), 'Brand still approves Brand');
$assert(!Policy::permits($identity('GA'), 'GENERAL_AFFAIR', $grant, true, 'same','same'), 'GA self-approval denied');
$assert(!Policy::permits($identity('GA'), 'GENERAL_AFFAIR', [], true, 'a','b'), 'GA permission deny');
$assert(Policy::permits(['role'=>'ADMIN','level'=>'DEFAULT','active'=>true], 'GENERAL_AFFAIR', $grant, true, 'admin','user'), 'Admin remains allowed with grants');
$assert(!Policy::permits(['role'=>'ADMIN','level'=>'DEFAULT','active'=>true], 'GENERAL_AFFAIR', $grant, true, 'user','user'), 'Admin self-approval denied');
foreach (['OPERASIONAL','HUMAN_RESOURCE','FINANCE','PURCHASING','WAREHOUSE'] as $chamber) {
    $assert(Policy::expectedExecutiveLevel($chamber) === $entitlements[$chamber]['level'], "unrelated mapping unchanged: $chamber");
}
echo "PASS: $checks ERP V7 I02-HF01 GA/BRAND isolation checks (no DB changes).\n";
