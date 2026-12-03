<?php

declare(strict_types=1);

/** No vendor or DB required. Run: php backend/tools/erp_v7_i02_catalog_smoke.php */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
$base = dirname(__DIR__);
require_once $base . '/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php';
require_once $base . '/app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php';
require_once $base . '/app/Support/PurchasingV2/FundRequestV2V7I02MatrixCatalog.php';

use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;
use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as Policy;

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) { fwrite(STDERR, "FAIL (#$checks): $message\n"); exit(1); }
};
$entitlements = Catalog::chamberEntitlements();
$menus = Catalog::newMenus();
$permissions = Catalog::newPermissions();
$assert(count($entitlements) === 7, 'exactly 7 document chambers');
$assert(count($menus) === 14, '7 monitor and 7 approval menu rows');
$assert(count($permissions) === 21, '21 unique new permissions');
$assert(count(array_unique(array_keys($menus))) === 14, 'unique codes');
$assert(count(array_unique($permissions)) === 21, 'no accidental shared permissions');
$assert($entitlements['GENERAL_AFFAIR']['level'] === 'GA', 'GA -> GA');
$assert($entitlements['BRAND']['level'] === 'BRAND', 'BRAND remains BRAND');
$assert(Policy::isExecutiveLevelForChamber('GA', 'GENERAL_AFFAIR'), 'GA level approves GA');
$assert(!Policy::isExecutiveLevelForChamber('BRAND', 'GENERAL_AFFAIR'), 'BRAND does not approve GA');
$assert(!Policy::isExecutiveLevelForChamber('GA', 'BRAND'), 'GA does not approve BRAND');
$assert(!isset($entitlements['EXECUTIVE']), 'Executive is not a requester chamber');
$assert(Catalog::PORTAL_CODE === 'pur-v2-fund-requests', 'existing PRv2 portal reused');
$assert(count(Catalog::DEPRECATED_CODES) === 2, 'two legacy override entitlements annotated');
foreach ($entitlements as $chamber => $item) {
    $assert(isset(Policy::CHAMBER_LEVEL[$chamber]), 'policy mapping exists: ' . $chamber);
    $assert(Policy::CHAMBER_LEVEL[$chamber] === $item['level'], 'policy and catalog agree: ' . $chamber);
    $assert(isset($menus[$item['monitor_menu']], $menus[$item['approval_menu']]), 'menu rows exist: ' . $chamber);
    $assert(str_starts_with($item['request_view'], 'purchasing_v2.request.'), 'existing view reuse');
    $assert(str_starts_with($item['request_create'], 'purchasing_v2.request.'), 'existing create reuse');
    $assert($menus[$item['monitor_menu']]['permission_view'] === $item['monitor_view'], 'monitor binding');
    $assert($menus[$item['approval_menu']]['permission_view'] === $item['approval_view'], 'approval view binding');
    $assert($menus[$item['approval_menu']]['permission_update'] === $item['approval_process'], 'approval edit/process binding');
    $assert($menus[$item['approval_menu']]['permission_create'] === null, 'no approval create privilege');
    $assert($menus[$item['monitor_menu']]['permission_update'] === null, 'no monitor process privilege');
    $assert($menus[$item['monitor_menu']]['permission_delete'] === null, 'no monitor delete privilege');
    $assert(in_array($item['monitor_view'], $permissions, true), 'monitor in permission list');
    $assert(in_array($item['approval_view'], $permissions, true), 'approval view in permission list');
    $assert(in_array($item['approval_process'], $permissions, true), 'approval process in permission list');
    $assert(Catalog::expectedRequesterRoles($chamber) !== [], 'role candidates defined');
    $assert(!in_array('EXECUTIVE', Catalog::expectedRequesterRoles($chamber), true), 'requester not executive');
    $assert(!in_array('ADMIN', Catalog::expectedRequesterRoles($chamber), true), 'requester not admin');
    foreach ([$menus[$item['monitor_menu']], $menus[$item['approval_menu']]] as $definition) {
        $assert(str_starts_with($definition['path'], '/'), 'menu path absolute');
        $assert(!str_contains($definition['path'], '/report/fund-requests'), 'no legacy PR fallback');
        $assert(!str_contains($definition['path'], '/v17/'), 'no V17 runtime dependency');
        $assert($definition['permission_delete'] === null, 'no deletion permission');
    }
}
$assert(Catalog::expectedRequesterRoles('UNKNOWN') === [], 'unknown chamber fails closed');
$assert(!array_intersect(Catalog::DEPRECATED_CODES, array_keys($menus)), 'legacy menu not overwritten');
echo "PASS: $checks ERP V7 I02 catalog checks (no DB or grants changed)\n";
