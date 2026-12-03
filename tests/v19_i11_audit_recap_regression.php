<?php
/** V19-I11 contract and pure-calculator regressions; no DB required. */
$root = dirname(__DIR__);
$files = [
    'route' => $root.'/routes/general_affair_modules/10_inventory_audit.php',
    'recap_controller' => $root.'/app/Http/Controllers/Api/V1/GeneralAffair/V19InventoryAuditRecapController.php',
    'recap_service' => $root.'/app/Services/GeneralAffair/V19InventoryAuditRecapService.php',
    'export_service' => $root.'/app/Services/GeneralAffair/V19InventoryAuditMonthlyExportService.php',
];
foreach ($files as $name => $file) {
    if (!is_file($file)) throw new RuntimeException("Missing {$name}");
    $result = shell_exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file).' 2>&1');
    if (!str_contains((string) $result, 'No syntax errors detected')) throw new RuntimeException("Syntax {$name}: {$result}");
}
require_once $files['recap_service'];
use App\Services\GeneralAffair\V19InventoryAuditRecapService;
$cases = [
    ['name' => 'unchecked excluded', 'line' => ['is_checked' => false, 'system_quantity' => 10, 'actual_quantity' => null, 'actual_condition' => 'Rusak'], 'expected' => [0, 0, 0, 1]],
    ['name' => 'shortage', 'line' => ['is_checked' => true, 'system_quantity' => 10, 'actual_quantity' => 7, 'actual_condition' => 'Baik'], 'expected' => [3, 0, 3, 0]],
    ['name' => 'damaged', 'line' => ['is_checked' => true, 'system_quantity' => 10, 'actual_quantity' => 10, 'actual_condition' => 'Rusak'], 'expected' => [0, 10, 10, 0]],
    ['name' => 'shortage plus damaged without overlap', 'line' => ['is_checked' => true, 'system_quantity' => 10, 'actual_quantity' => 8, 'actual_condition' => 'Rusak'], 'expected' => [2, 8, 10, 0]],
    ['name' => 'minor damage separately', 'line' => ['is_checked' => true, 'system_quantity' => 10, 'actual_quantity' => 10, 'actual_condition' => 'Sedikit Rusak'], 'expected' => [0, 0, 0, 0]],
    ['name' => 'surplus not negative purchase', 'line' => ['is_checked' => true, 'system_quantity' => 6, 'actual_quantity' => 9, 'actual_condition' => 'Baik'], 'expected' => [0, 0, 0, 0]],
    ['name' => 'fractional inventory', 'line' => ['is_checked' => true, 'system_quantity' => '5.350', 'actual_quantity' => '4.125', 'actual_condition' => 'Baik'], 'expected' => [1.225, 0, 1.225, 0]],
];
foreach ($cases as $case) {
    $calc = V19InventoryAuditRecapService::quantityMetrics($case['line']);
    $values = [$calc['missing_qty'], $calc['damaged_qty'], $calc['needed_purchase_qty'], $calc['unchecked_count']];
    foreach ($values as $i => $value) { if (abs((float) $value - (float) $case['expected'][$i]) > 0.00001) throw new RuntimeException($case['name'].': '.json_encode($values)); }
}
$minor = V19InventoryAuditRecapService::quantityMetrics($cases[4]['line']);
if ($minor['minor_damaged_qty'] !== 10.0) throw new RuntimeException('Minor damage must be recorded separately.');
$extra = V19InventoryAuditRecapService::quantityMetrics($cases[5]['line']);
if ($extra['surplus_qty'] !== 3.0) throw new RuntimeException('Surplus qty missing.');
$route = file_get_contents($files['route']);
if (strpos($route, "'/recap-monthly'") === false || strpos($route, "'/recap-monthly'") > strpos($route, "Route::get('/{id}'")) throw new RuntimeException('Recap route is shadowed');
if (!str_contains($route, 'permission_or_snapshot:ga.inventory_audit.view')) throw new RuntimeException('Missing Access Matrix check');
$recapService = file_get_contents($files['recap_service']);
foreach (['allowedOutletIds', 'audit_sequence', '$history->last()', 'whereIn(\'audit_id\'', 'is_checked', 'inventory_item_id', 'missing_qty', 'damaged_qty', 'needed_purchase_qty'] as $marker) {
    if (!str_contains($recapService, $marker)) throw new RuntimeException('Missing scope/calculation marker '.$marker);
}
$export = file_get_contents($files['export_service']);
foreach (['Ringkasan Outlet', 'Riwayat Audit', 'Detail Item', 'Rekap Kebutuhan Beli', 'Rincian Beli Rusak'] as $sheet) {
    if (!str_contains($export, $sheet)) throw new RuntimeException('Missing Excel sheet '.$sheet);
}
echo 'V19-I11 PASS: '.count($cases).' pure-calculator cases, ACL, latest revision, schema and export sheets (static contract).'.PHP_EOL;
