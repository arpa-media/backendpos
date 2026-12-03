<?php
// Dependency-free I07 structural/security contract gate. Run Laravel integration tests in deployment.
$root = dirname(__DIR__);
$files = [
    'migration' => 'database/migrations/2026_10_23_100000_v19_i07_ga_ticket_item_links.php',
    'model' => 'app/Models/GeneralAffair/GaTicketItemLink.php',
    'controller' => 'app/Http/Controllers/Api/V1/GeneralAffair/V19GaTicketItemLinkController.php',
    'routes' => 'routes/general_affair_modules/23_v19_i07_ticket_item_links.php',
];
$body = [];
foreach ($files as $kind => $path) {
    $full = $root.'/'.$path;
    if (! is_file($full)) throw new RuntimeException("Missing {$kind}: {$path}");
    $result = shell_exec('php -l '.escapeshellarg($full).' 2>&1');
    if (! str_contains($result ?: '', 'No syntax errors detected')) throw new RuntimeException("Invalid PHP {$path}: {$result}");
    $body[$kind] = file_get_contents($full);
}
foreach (['ga_ticket_item_links','->unique()',"'item_type'", "'ticket_id'", 'function down()'] as $token) {
    if (! str_contains($body['migration'], $token)) throw new RuntimeException("Migration missing: {$token}");
}
foreach (['auth:sanctum','permission_or_snapshot:ga.ticketing.view','permission_or_snapshot:ga.ticketing.update',
    'permission_or_snapshot:report.ga.ticketing.view','permission_or_snapshot:report.ga.ticketing.update',
    '/tickets/{ticketId}/options'] as $token) {
    if (! str_contains($body['routes'], $token)) throw new RuntimeException("Routes missing: {$token}");
}
foreach (["where('requester_user_id'", "where('outlet_id', ", 'lockForUpdate()',
    'Asset::query()->findOrFail', 'InventoryItem::query()->findOrFail',
    'ASSET_LINK_CHANGED', "'from_status' => null, 'to_status' => null", 'outlet_mismatch', "if ($".'oldKey === $nextKey)', 'TicketWorkflowService',
    "'item_type' =>", "'item_id' =>", 'updateOrCreate', 'withTrashed()',
    "blank($".'ticket->outlet_id)', 'ValidationException::withMessages'] as $token) {
    if (! str_contains($body['controller'], $token)) throw new RuntimeException("Controller missing: {$token}");
}
foreach (['DB::table(\'ga_assets\')->update', 'DB::table(\'ga_inventory_items\')->update',
    'decrement(', 'increment(', '->forceDelete('] as $unsafe) {
    if (str_contains($body['controller'], $unsafe)) throw new RuntimeException("Forbidden stock/ledger operation {$unsafe}");
}
echo "V19-I07: PASS PHP lint, non-destructive schema, ticket owner/outlet guard, ACL and idempotent event contract\n";
