<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';

use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;

function assertSafety(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
}

$config = require dirname(__DIR__, 2) . '/config/purchasing_v2.php';
assertSafety(($config['enabled'] ?? null) === false, 'V2 enabled flag must remain OFF');
assertSafety(($config['writes_enabled'] ?? null) === false, 'V2 writes flag must remain OFF');
$source = file_get_contents(dirname(__DIR__, 2) . '/database/migrations/2026_10_31_190000_create_purchasing_v2_access_catalog.php');
assertSafety($source !== false, 'Migration readable');
assertSafety(!str_contains($source, 'syncPermissions('), 'Migration cannot sync permissions');
assertSafety(!str_contains($source, 'givePermissionTo('), 'Migration cannot grant roles');
assertSafety(!str_contains($source, 'assignRole('), 'Migration cannot assign roles');
assertSafety(!str_contains($source, "DB::table('access_role_menu_permissions')->insert"), 'Migration cannot create direct Access Matrix grants');
assertSafety(!str_contains($source, "DB::table('access_role_portal_permissions')->insert"), 'Migration cannot create portal grants');
assertSafety(count(Catalog::permissions()) === 24, 'Expected permission catalog size');
assertSafety(Catalog::actionClass('SETTLE') === 'system', 'Settlement is not human-grantable');
echo "PASS I03 fail-closed: flags OFF, no automatic role grants or payment binding.\n";
