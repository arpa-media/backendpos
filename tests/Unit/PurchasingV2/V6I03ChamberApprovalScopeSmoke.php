<?php

declare(strict_types=1);

// Pure policy smoke: Laravel app/database not required.
require_once dirname(__DIR__, 3) . '/app/Services/PurchasingV2/FundRequestV2V4I01Hf01Scope.php';
use App\Services\PurchasingV2\FundRequestV2V4I01Hf01Scope as Scope;

$cases = [
    ['HR','HUMAN_RESOURCE'], ['OPERASIONAL','OPERASIONAL'], ['FINANCE','FINANCE'],
    ['GA','GENERAL_AFFAIR'], ['PURCHASING','PURCHASING'], ['BRAND','BRAND'],
    ['WAREHOUSE','WAREHOUSE'],
];
$n = 0;
foreach ($cases as [$level,$chamber]) {
    if (!Scope::matches('EXECUTIVE',$level,$chamber)) throw new RuntimeException('Wrong scope ' . $chamber);
    $n++;
    foreach (['FINANCE','HUMAN_RESOURCE','BRAND'] as $other) {
        if ($other === $chamber) continue;
        if (Scope::matches('EXECUTIVE',$level,$other)) throw new RuntimeException('Cross-chamber ' . $chamber);
        $n++;
    }
    if (Scope::matches('HR',$level,$chamber)) throw new RuntimeException('Non-executive role');
    $n++;
}
if (Scope::matches('EXECUTIVE','DEFAULT','HUMAN_RESOURCE')) throw new RuntimeException('Default wildcard');
$n++;
fwrite(STDOUT, "PASS ERP V6 I03 {$n} executive level scope checks\n");
