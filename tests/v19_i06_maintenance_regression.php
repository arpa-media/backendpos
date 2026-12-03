<?php
// Standalone, dependency-free static contract checks for I06 migration/controller/route.
$root = dirname(__DIR__);
$files = [
    'migration' => $root.'/database/migrations/2026_10_23_090000_v19_i06_ga_item_cards_maintenance.php',
    'controller' => $root.'/app/Http/Controllers/Api/V1/GeneralAffair/V19GaItemMaintenanceController.php',
    'modelCard' => $root.'/app/Models/GeneralAffair/GaItemCard.php',
    'modelRecord' => $root.'/app/Models/GeneralAffair/GaMaintenanceRecord.php',
    'routes' => $root.'/routes/general_affair_modules/22_v19_i06_item_cards_maintenance.php',
];
foreach ($files as $name=>$path) {
    if (! is_file($path)) throw new RuntimeException("Missing {$name}: {$path}");
    $code = file_get_contents($path);
    $check = shell_exec('php -l '.escapeshellarg($path).' 2>&1');
    if (! str_contains($check ?: '', 'No syntax errors detected')) throw new RuntimeException("PHP lint: {$name}: {$check}");
    echo "PASS {$name} PHP syntax\n";
}
$m = file_get_contents($files['migration']);
foreach (['ga_item_cards','ga_item_maintenance_records','ga-maintenance-history-v19','/general-affair/maintenance-history','ga.maintenance.view','ga.maintenance.create','ga.maintenance.update','access_role_menu_permissions','function down()'] as $token) {
    if (! str_contains($m, $token)) throw new RuntimeException("Migration contract missing {$token}");
}
echo "PASS additive schema & Access Matrix\n";
$c = file_get_contents($files['controller']);
foreach (['Asset::withTrashed()', 'InventoryItem::withTrashed()', 'Rule::in', 'where(\'item_type\'', 'history_limited', 'status', 'after_or_equal:service_date', 'updated_by_user_id', 'PermissionOrSnapshot'] as $token) {
    if (! str_contains($c, $token)) throw new RuntimeException("Controller missing {$token}");
}
foreach (['->delete(', '->forceDelete(', 'decrement(', 'increment('] as $unsafe) {
    if (str_contains($c, $unsafe)) throw new RuntimeException("Forbidden side-effect: {$unsafe}");
}
echo "PASS card/maintenance validation and no stock write endpoints\n";
$r = file_get_contents($files['routes']);
foreach (['auth:sanctum', 'ga.maintenance.view', 'ga.maintenance.create', 'ga.maintenance.update', 'item-cards', 'maintenance-records'] as $token) {
    if (! str_contains($r, $token)) throw new RuntimeException("Missing route/permission {$token}");
}
echo "PASS guarded endpoints\nV19-I06 static regression PASS\n";
