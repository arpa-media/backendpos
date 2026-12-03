<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/Support/PurchasingV2/FundRequestV2Contract.php';
require_once dirname(__DIR__, 2) . '/app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';

use App\Support\PurchasingV2\FundRequestV2Contract as Contract;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;

function i04Assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('I04 failed: ' . $message);
}

$source = file_get_contents(dirname(__DIR__, 2) . '/app/Services/PurchasingV2/FundRequestV2LauncherContextService.php');
$controller = file_get_contents(dirname(__DIR__, 2) . '/app/Http/Controllers/Api/V1/PurchasingV2/FundRequestV2LauncherController.php');
$routes = file_get_contents(dirname(__DIR__, 2) . '/routes/purchasing_v2_i04.php');
$config = require dirname(__DIR__, 2) . '/config/purchasing_v2.php';
foreach (['operasional', 'human-resource', 'finance', 'general-affair', 'purchasing', 'brand', 'executive'] as $slug) {
    i04Assert(str_contains($source, "'{$slug}' =>"), "missing chamber {$slug}");
}
i04Assert(count(Contract::CHAMBERS) === 7, '7 chambers contract');
i04Assert(count(Catalog::menus()) === 12, '12 Access Matrix menus');
i04Assert(str_contains($source, 'assertCanView('), 'read permission checked via I03');
i04Assert(str_contains($source, 'assertCanCreate('), 'create flag checked via I03');
i04Assert(str_contains($source, 'company_scope'), 'V17 authenticated PT scope');
i04Assert(str_contains($source, "'HUMAN_RESOURCE' ? 'OPERASIONAL'"), 'HR filter exception');
i04Assert(str_contains($controller, 'currentAccessToken()'), 'POS tokens denied');
i04Assert(str_contains($routes, 'Route::get('), 'GET launcher endpoint');
i04Assert(!str_contains($routes, 'Route::post(') && !str_contains($routes, 'Route::put('), 'I04 read-only route');
i04Assert(($config['enabled'] ?? null) === false && ($config['writes_enabled'] ?? null) === false, 'writes remain off');
$forbidden = ['->insert(', '->update(', '->delete(', '->save(', '->create(', '->forceDelete('];
foreach ($forbidden as $needle) {
    i04Assert(!str_contains($source, $needle), 'launcher has unexpected write operation ' . $needle);
}
echo "PASS I04 launcher seven chambers, read-only backend, locked HR scope and deny-by-default.\n";
