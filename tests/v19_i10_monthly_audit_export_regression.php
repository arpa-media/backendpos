<?php
// Fast static regression (no vendor/MySQL required). Database integration remains mandatory in UAT.
$root = dirname(__DIR__);
$files = [
    'route' => $root.'/routes/general_affair_modules/10_inventory_audit.php',
    'controller' => $root.'/app/Http/Controllers/Api/V1/GeneralAffair/V19InventoryAuditExportController.php',
    'service' => $root.'/app/Services/GeneralAffair/V19InventoryAuditMonthlyExportService.php',
];
foreach ($files as $name => $path) {
    if (!is_file($path)) throw new RuntimeException("Missing {$name}");
    $check = shell_exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($path).' 2>&1');
    if (!str_contains((string)$check, 'No syntax errors detected')) throw new RuntimeException("{$name}: {$check}");
}
$service = file_get_contents($files['service']);
foreach (['allowedOutletIds', 'audit_year', 'audit_month', 'whereIn', 'audit_sequence', 'array_chunk', 'downloadWorkbook', 'Ringkasan Outlet', 'Riwayat Audit', 'Detail Item'] as $marker) {
    if (!str_contains($service, $marker)) throw new RuntimeException("Missing {$marker}");
}
$routes = file_get_contents($files['route']);
if (strpos($routes, '/export-monthly') > strpos($routes, "Route::get('/{id}',")) throw new RuntimeException('Route shadowed by dynamic audit ID');
if (!str_contains($routes, 'permission_or_snapshot:ga.inventory_audit.view')) throw new RuntimeException('Missing read permission');
echo "V19-I10 PASS: PHP syntax, export scope, workbook, route ordering and ACL contract (static)\n";
