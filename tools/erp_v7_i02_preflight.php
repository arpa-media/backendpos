<?php

declare(strict_types=1);

/** CLI read-only audit: php backend/tools/erp_v7_i02_preflight.php [--db] */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
$backend = dirname(__DIR__);
$must = [
    'app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php',
    'app/Services/PurchasingV2/FundRequestV2V7I01ApprovalAccessService.php',
    'app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php',
    'app/Support/PurchasingV2/FundRequestV2V7I02MatrixCatalog.php',
    'database/migrations/2026_11_10_091000_erp_v7_i02_prv2_matrix_catalog.php',
];
$fail = false;
foreach ($must as $path) {
    $ok = is_file($backend . '/' . $path);
    echo ($ok ? '[OK] ' : '[FAIL] ') . $path . "\n";
    if (!$ok) $fail = true;
}
if ($fail) exit(2);
if (!in_array('--db', $argv, true)) {
    echo "Use --db for a read-only audit of the LIVE Matrix; never assumes the uploaded dump is current.\n";
    exit(0);
}
if (!is_file($backend . '/vendor/autoload.php')) {
    fwrite(STDERR, "[FAIL] Missing Laravel vendor/autoload.php\n"); exit(2);
}
require $backend . '/vendor/autoload.php';
$app = require $backend . '/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$required = ['access_roles','access_levels','access_portals','access_menus',
    'access_role_menu_permissions','access_role_portal_permissions','permissions'];
foreach ($required as $table) {
    if (!\Illuminate\Support\Facades\Schema::hasTable($table)) {
        fwrite(STDERR, "[FAIL] Missing table: $table\n"); exit(2);
    }
}
$catalog = \App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog::class;
$portal = \Illuminate\Support\Facades\DB::table('access_portals')
    ->where('code', $catalog::PORTAL_CODE)->where('is_active', true)->first(['id']);
if (!$portal) { fwrite(STDERR, "[FAIL] PRv2 portal missing/inactive\n"); exit(2); }
$roleCodes = \Illuminate\Support\Facades\DB::table('access_roles')->where('is_active', true)
    ->pluck('code')->map(static fn ($v) => strtoupper((string) $v))->all();
$levelCodes = \Illuminate\Support\Facades\DB::table('access_levels')->where('is_active', true)
    ->pluck('code')->map(static fn ($v) => strtoupper((string) $v))->all();
$missing = [];
$grants = 0;
foreach ($catalog::chamberEntitlements() as $chamber => $entry) {
    $matched = array_values(array_filter($levelCodes, static fn ($level) =>
        \App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy::isExecutiveLevelForChamber($level, $chamber)));
    $roles = array_values(array_intersect($roleCodes, $catalog::expectedRequesterRoles($chamber)));
    printf("[MAPPING] %-15s request=%s exec=%s levels=%s\n", $chamber,
        $roles ? implode('|', $roles) : '(no matching role)', $entry['level'],
        $matched ? implode('|', $matched) : '(no matching level)');
    if (!$matched) $missing[] = 'level:' . $chamber;
    if (!$roles) $missing[] = 'requester_role:' . $chamber;
}
foreach ($catalog::newMenus() as $definition) {
    $m = \Illuminate\Support\Facades\DB::table('access_menus')->where('code', $definition['code'])->first();
    if (!$m || (string) $m->portal_id !== (string) $portal->id || !(bool) $m->is_active) {
        $missing[] = 'menu:' . $definition['code']; continue;
    }
    foreach (['permission_view', 'permission_create', 'permission_update', 'permission_delete'] as $field) {
        if (($m->{$field} ?? null) !== $definition[$field]) $missing[] = 'mismatch:' . $definition['code'] . ':' . $field;
    }
    $grants += (int) \Illuminate\Support\Facades\DB::table('access_role_menu_permissions')
        ->where('menu_id', $m->id)->count();
}
foreach ($catalog::newPermissions() as $name) {
    if (!\Illuminate\Support\Facades\DB::table('permissions')->where('name', $name)
        ->where('guard_name', 'web')->exists()) $missing[] = 'permission:' . $name;
}
foreach ($missing as $key) echo '[WARN] ' . $key . "\n";
echo 'Matrix grant rows for new menus: ' . $grants . " (created only by administrator, NOT by migration)\n";
echo 'Runtime approval: unchanged; I03-I07 will activate new policy and queues.' . "\n";
echo 'Catalog: ' . (count(array_filter($missing, static fn ($v) => str_starts_with($v, 'menu:') || str_starts_with($v, 'permission:') || str_starts_with($v, 'mismatch:'))) === 0 ? 'READY' : 'INCOMPLETE') . "\n";
