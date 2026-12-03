<?php

declare(strict_types=1);

// Standalone smoke suite; no Laravel vendor, database, or PHPUnit required.
require_once dirname(__DIR__) . '/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php';

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as Policy;

$checks = 0;
$failures = [];
$assert = static function (bool $actual, bool $expected, string $name) use (&$checks, &$failures): void {
    ++$checks;
    if ($actual !== $expected) $failures[] = $name;
};
$grant = ['matrix_view' => true, 'matrix_process' => true, 'spatie_view' => true, 'spatie_process' => true];
$mapping = [
    'OPERASIONAL' => 'OPERASIONAL',
    'HUMAN_RESOURCE' => 'HR',
    'FINANCE' => 'FINANCE',
    'BRAND' => 'BRAND',
    'GENERAL_AFFAIR' => 'GA',
    'PURCHASING' => 'PURCHASING',
    'WAREHOUSE' => 'WAREHOUSE',
];
foreach ($mapping as $source => $level) {
    $identity = ['active' => true, 'role' => 'EXECUTIVE', 'level' => $level];
    $assert(Policy::expectedExecutiveLevel($source) === $level, true, "$source expected level");
    $assert(Policy::permits($identity, $source, $grant), true, "$source executive view");
    $assert(Policy::permits($identity, $source, $grant, true, 'A', 'B'), true, "$source executive process");
    $assert(Policy::permits($identity, $source, $grant, true, 'A', 'A'), false, "$source no self approval");
    $assert(Policy::permits($identity, $source, $grant, true, '', 'B'), false, "$source missing actor");
    $assert(Policy::permits($identity, $source, $grant, true, 'A', ''), false, "$source missing owner");
    $assert(Policy::permits(['active'=>true,'role'=>'EXECUTIVE','level'=>'DEFAULT'], $source, $grant, true, 'A', 'B'), false, "$source executive wildcard deny");
    $assert(Policy::permits(['active'=>true,'role'=>'OPERASIONAL','level'=>$level], $source, $grant, true, 'A', 'B'), false, "$source requester role cannot approve");
    $assert(Policy::permits(['active'=>false,'role'=>'EXECUTIVE','level'=>$level], $source, $grant, true, 'A', 'B'), false, "$source inactive deny");
    foreach (['matrix_view','matrix_process','spatie_view','spatie_process'] as $field) {
        $reduced = $grant; $reduced[$field] = false;
        $assert(Policy::permits($identity, $source, $reduced, true, 'A', 'B'), false, "$source revoked $field deny");
    }
}
foreach (['HR', 'EXECUTIVE', 'UNKNOWN', ''] as $source) {
    $assert(Policy::permits(['active'=>true,'role'=>'EXECUTIVE','level'=>'BRAND'], $source, $grant, true, 'A', 'B'), false, "invalid source $source");
}
foreach (['BRAND','HR','FINANCE','PURCHASING','WAREHOUSE','ALL','*','DEFAULT'] as $level) {
    $assert(Policy::permits(['active'=>true,'role'=>'EXECUTIVE','level'=>$level], 'GENERAL_AFFAIR', $grant, true, 'A', 'B'), false, "GA->GA only; not $level");
}
foreach (['GA', 'GENERAL_AFFAIR'] as $level) {
    $assert(Policy::permits(['active'=>true,'role'=>'EXECUTIVE','level'=>$level], 'GENERAL_AFFAIR', $grant, true, 'A', 'B'), true, "GA accepts explicit alias $level");
    $assert(Policy::permits(['active'=>true,'role'=>'EXECUTIVE','level'=>$level], 'BRAND', $grant, true, 'A', 'B'), false, "GA level cannot approve BRAND: $level");
}
$assert(Policy::permits(['active'=>true,'role'=>'EXECUTIVE','level'=>'OPERATION'], 'OPERASIONAL', $grant, true, 'A', 'B'), true, 'Explicit Operation level alias');
$assert(Policy::permits(['active'=>true,'role'=>'EXECUTIVE','level'=>'PURCHASING & PROCUREMENT'], 'PURCHASING', $grant, true, 'A', 'B'), true, 'Explicit Purchasing level alias');
$assert(Policy::permits(['active'=>true,'role'=>'EXECUTIVE','level'=>'HUMAN_RESOURCE'], 'HUMAN_RESOURCE', $grant, true, 'A', 'B'), true, 'Explicit HR level alias');
$assert(Policy::permits(['active'=>true,'role'=>'ADMIN','level'=>'DEFAULT'], 'HUMAN_RESOURCE', $grant, true, 'A', 'B'), true, 'Admin/Default with grants may process');
$assert(Policy::permits(['active'=>true,'role'=>'ADMIN','level'=>'DEFAULT'], 'HUMAN_RESOURCE', $grant, true, 'A', 'A'), false, 'Admin cannot self approve');
$assert(Policy::permits(['active'=>true,'role'=>'ADMIN','level'=>'ALL'], 'HUMAN_RESOURCE', $grant, true, 'A', 'B'), false, 'Admin wrong level denied');
$assert(Policy::permits(['active'=>true,'role'=>'ADMIN','level'=>'DEFAULT'], 'HUMAN_RESOURCE', []), false, 'Admin role alone not a grant');
$assert(Policy::permits(['active'=>true,'role'=>'EXECUTIVE','level'=>'GA'], 'GENERAL_AFFAIR', ['matrix_view'=>true,'spatie_view'=>true]), true, 'View does not require process grant');
$assert(Policy::permits(['active'=>true,'role'=>'EXECUTIVE','level'=>'GA'], 'GENERAL_AFFAIR', ['matrix_view'=>true,'spatie_view'=>true], true, 'A', 'B'), false, 'Process requires process grants');

if ($failures) {
    fwrite(STDERR, "FAIL: ".count($failures)." of $checks checks\n".implode("\n", $failures)."\n");
    exit(1);
}
echo "PASS: $checks ERP V7 I01 policy checks (no DB, no flow mutation).\n";
