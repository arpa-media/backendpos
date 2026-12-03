<?php

declare(strict_types=1);

/** CLI-only read-only preflight. Usage: php backend/tools/erp_v7_i01_preflight.php [--db] */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$backend = dirname(__DIR__);
$mustExist = [
    'app/Support/PurchasingV2/FundRequestV2PermissionCatalog.php',
    'app/Services/PurchasingV2/FundRequestV2MatrixAccessService.php',
    'app/Services/PurchasingV2/FundRequestV2ReimburseService.php',
    'app/Models/PurchasingV2/FundRequestV2.php',
    'app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php',
    'app/Services/PurchasingV2/FundRequestV2V7I01MatrixIdentityResolver.php',
    'app/Services/PurchasingV2/FundRequestV2V7I01ApprovalAccessService.php',
];
$failed = false;
echo "ERP V7 I01 — read-only preflight\n";
foreach ($mustExist as $file) {
    $exists = is_file($backend . DIRECTORY_SEPARATOR . $file);
    echo ($exists ? '[OK]   ' : '[FAIL] ') . $file . "\n";
    if (!$exists) $failed = true;
}
if ($failed) exit(2);
if (!in_array('--db', $argv, true)) {
    echo "Source files present. Add --db to inspect role/level codes in live DB (read-only).\n";
    exit(0);
}
if (!is_file($backend.'/vendor/autoload.php')) {
    fwrite(STDERR, "Cannot inspect database: backend/vendor/autoload.php missing (run composer install).\n");
    exit(2);
}
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
try {
    foreach (['access_roles', 'access_levels', 'user_access_assignments', 'access_portals', 'access_menus'] as $table) {
        if (!\Illuminate\Support\Facades\Schema::hasTable($table)) {
            fwrite(STDERR, "[FAIL] Missing live DB table: $table\n");
            exit(2);
        }
    }
    $levels = \Illuminate\Support\Facades\DB::table('access_levels')->where('is_active', true)
        ->pluck('code')->map(static fn ($v) => strtoupper((string) $v))->unique()->sort()->values()->all();
    $roles = \Illuminate\Support\Facades\DB::table('access_roles')->where('is_active', true)
        ->pluck('code')->map(static fn ($v) => strtoupper((string) $v))->unique()->sort()->values()->all();
    echo 'Active role codes: '.implode(', ', $roles)."\n";
    echo 'Active level codes: '.implode(', ', $levels)."\n";
    $mapping = \App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy::CHAMBER_LEVEL;
    foreach ($mapping as $chamber => $target) {
        $matched = array_values(array_filter($levels, static fn ($v) =>
            \App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy::isExecutiveLevelForChamber($v, $chamber)));
        echo sprintf('[%s] %s -> EXECUTIVE/%s; matched active codes: %s',
            $matched ? 'OK' : 'WARN', $chamber, $target, $matched ? implode('|', $matched) : '(none)') . "\n";
    }
    echo "WARN means no matching active level currently exists; I01 does NOT auto-create or auto-grant it.\n";
} catch (\Throwable $exception) {
    fwrite(STDERR, '[FAIL] DB preflight: '.get_class($exception).' — '.$exception->getMessage()."\n");
    exit(2);
}
