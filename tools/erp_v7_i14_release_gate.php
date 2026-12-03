<?php

declare(strict_types=1);

/** Read-only ERP V7 I14 integration readiness gate. No DB writes, no migrations. */
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__, 2);
$checkDb = in_array('--db', $argv, true);
$regress = in_array('--regression', $argv, true);
$passes = 0;
$failures = [];
$assert = static function (bool $ok, string $message) use (&$passes, &$failures): void {
    if ($ok) { $passes++; return; }
    $failures[] = $message;
    fwrite(STDERR, "FAIL {$message}\n");
};
$has = static function (string $path, string $needle) use ($root): bool {
    $full = $root.'/'.$path;
    return is_file($full) && str_contains((string)file_get_contents($full), $needle);
};
$files = [
    'backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php',
    'backend/app/Support/PurchasingV2/FundRequestV2V7I02MatrixCatalog.php',
    'backend/app/Services/PurchasingV2/FundRequestV2V7I03DataScopeService.php',
    'backend/app/Domain/PurchasingV2/FundRequestV2V7I04ExecutiveTaskContract.php',
    'backend/app/Services/PurchasingV2/FundRequestV2V7I05ChamberApprovalGate.php',
    'backend/app/Domain/PurchasingV2/FundRequestV2V7I06QueueContract.php',
    'backend/app/Domain/PurchasingV2/FundRequestV2V7I07FinanceEvidence.php',
    'backend/app/Services/PurchasingV2/FundRequestV2V7I14EvidenceProjection.php',
    'backend/app/Http/Middleware/ErpV7I10ReportOnlyGate.php',
    'backend/app/Http/Controllers/Api/V1/Spv/SpvV7I11KpiSquadController.php',
    'frontend - Backoffice/src/modules/purchasing-v2/v7I08ApprovalCards.mjs',
    'frontend - Backoffice/src/lib/accessMatrix.js',
    'frontend - Backoffice/src/lib/erpV7I10ReportOnly.mjs',
    'frontend - Backoffice/src/lib/spvV7I11KpiPolicy.mjs',
    'frontend - Backoffice/src/pages/spv/SpvV7I12SquadDetailModal.vue',
    'frontend - Backoffice/src/pages/spv/SpvV7I13PunishmentModal.vue',
];
foreach ($files as $file) $assert(is_file($root.'/'.$file), 'Missing ERP V7 dependency: '.$file);
$assert($has($files[0], "'GENERAL_AFFAIR' => 'GA'"), 'Hotfix GA level is not GA');
$assert($has($files[3], "'EXECUTIVE'"), 'V7 I04 task contract missing Executive');
$assert($has($files[4], "'matrix_process'"), 'V7 I05 decision gate missing Matrix Process');
$assert($has($files[5], "'REIMBURSE'"), 'V7 I06 mode REIMBURSE not registered');
$assert($has($files[6], "'EXECUTIVE_APPROVE'"), 'V7 I07 Finance proof missing Executive evidence');
$assert($has('backend/app/Services/PurchasingV2/FundRequestV2V7I07FinanceProofService.php', 'FundRequestV2V7I14EvidenceProjection::incomplete'), 'I14 projection hardening not installed');
$assert($has('backend/app/Services/PurchasingV2/FundRequestV2FinanceReviewerService.php', "assertReady(\$doc,'FINANCE_REVIEW'"), 'Finance Reviewer not using I07 locked proof');
$assert($has('backend/app/Services/PurchasingV2/FundRequestV2FinanceApproverService.php', "assertReady(\$doc,'FINANCE_APPROVAL'"), 'Finance Approver not using I07 locked proof');
$assert($has('backend/app/Services/PurchasingV2/FundRequestV2ReimburseService.php', 'FundRequestV2V7I07FinanceProofService'), 'Reimburse missing Finance handoff proof');
$assert($has('backend/bootstrap/app.php', 'ErpV7I10ReportOnlyGate'), 'Report-only middleware not active');
$assert($has('backend/routes/spv_i12.php', 'erp_v7_i11_spv_kpi.php')
    && $has('backend/routes/erp_v7_i11_spv_kpi.php', 'SpvV7I11KpiSquadController'), 'SPV KPI route missing');
$assert($has('frontend - Backoffice/src/router/index.js', 'v7-report-only-home'), 'Report-only landing missing');
$assert($has('frontend - Backoffice/src/router/index.js', 'SpvV7I11KpiSquadPage'), 'SPV KPI frontend route missing');
$assert(!$has('backend/app/Services/PurchasingV2/FundRequestV2V7I05ChamberApprovalGate.php', "'GENERAL_AFFAIR' => 'BRAND'"), 'GA incorrectly mapped to BRAND');
if ($regress) {
    $scripts = [
        'erp_v7_i01_policy_smoke.php','erp_v7_i02_catalog_smoke.php','erp_v7_i02_hf01_smoke.php',
        'erp_v7_i03_scope_smoke.php','erp_v7_i04_task_smoke.php','erp_v7_i05_policy_smoke.php',
        'erp_v7_i06_queue_smoke.php','erp_v7_i07_finance_smoke.php','erp_v7_i09_smoke.php',
        'erp_v7_i10_policy_smoke.php','erp_v7_i11_policy_smoke.php','erp_v7_i14_projection_smoke.php',
    ];
    foreach ($scripts as $script) {
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/backend/tools/'.$script);
        $lines = []; $code = 1;
        exec($command.' 2>&1', $lines, $code);
        $assert($code === 0, 'Regression failed: '.$script.' '.implode(' | ',array_slice($lines,-2)));
        if ($code === 0) echo 'PASS '.$script."\n";
    }
}
if ($checkDb) {
    $vendor = $root.'/backend/vendor/autoload.php';
    if (!is_file($vendor)) {
        $assert(false,'DB probe unavailable: backend/vendor/autoload.php not found; run this on installed Laravel project');
    } else {
        try {
            require_once $vendor;
            $app = require $root.'/backend/bootstrap/app.php';
            $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            foreach (['pur_v2_requests','pur_v2_approval_tasks','pur_v2_request_events',
                'access_menus','access_portals','access_role_menu_permissions','permissions'] as $table) {
                $assert(\Illuminate\Support\Facades\Schema::hasTable($table), 'Missing DB table: '.$table);
            }
            $catalog = \App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog::class;
            $portalId = \Illuminate\Support\Facades\DB::table('access_portals')
                ->where('code',$catalog::PORTAL_CODE)->value('id');
            $assert($portalId !== null,'PRv2 portal not migrated in access_portals');
            if ($portalId !== null) foreach ($catalog::chamberEntitlements() as $chamber => $entry) {
                foreach (['monitor_menu','approval_menu'] as $field) {
                    $present = \Illuminate\Support\Facades\DB::table('access_menus')
                        ->where('portal_id',$portalId)->where('code',$entry[$field])->where('is_active',true)->exists();
                    $assert($present,'Missing active I02 menu '.$entry[$field]);
                }
                foreach (['monitor_view','approval_view','approval_process'] as $field) {
                    $present = \Illuminate\Support\Facades\DB::table('permissions')
                        ->where('name',$entry[$field])->exists();
                    $assert($present,'Missing Spatie permission '.$entry[$field]);
                }
            }
            foreach (['v17-chamber-assignment','v17-chamber-approval','v17-executive-hierarchy'] as $retired) {
                $stillActive = \Illuminate\Support\Facades\DB::table('access_menus')
                    ->where('code',$retired)->where('is_active',true)->exists();
                $assert(!$stillActive, 'Retired I09 menu still active: '.$retired);
            }
        } catch (Throwable $e) {
            $assert(false,'DB probe failed: '.get_class($e).' '.$e->getMessage());
        }
    }
}
echo 'ERP V7 I14 RELEASE GATE: '.$passes.' PASS; '.count($failures).' FAIL';
if ($checkDb) echo '; DB mode read-only';
echo "\n";
exit($failures ? 1 : 0);
