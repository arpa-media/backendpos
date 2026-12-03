<?php

declare(strict_types=1);
/** ERP V7 I08 safe and idempotent installer: do not overwrite earlier iterations. */
$root = dirname(__DIR__, 2);
$check = in_array('--check', $argv, true);
$apply = in_array('--apply', $argv, true);
if ($check === $apply) {
    fwrite(STDERR, "Usage: php backend/tools/erp_v7_i08_apply.php --check|--apply\n");
    exit(2);
}
try {
    $patchId = 'ERP-V7-I08-EXECUTIVE-CHAMBER-UI';
    $folder = 'ERP_V7_I08';
    $manifest = json_decode((string) file_get_contents($root.'/'.$folder.'/MANIFEST.json'), true, 512, JSON_THROW_ON_ERROR);
    $data = json_decode((string) file_get_contents($root.'/'.$folder.'/replacements.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['patch_id'] ?? null) !== $patchId || ($data['patch_id'] ?? null) !== $patchId) {
        throw new RuntimeException('Manifest/replacements bukan ERP V7 I08.');
    }
    $targets = [
        "frontend - Backoffice/src/modules/purchasing-v2/i20Visibility.mjs",
        "frontend - Backoffice/src/modules/purchasing-v2/v5I02ApprovalNavigation.mjs",
        "frontend - Backoffice/src/pages/V17ChamberPortalPage.vue",
        "frontend - Backoffice/src/modules/warehouse/pages/WarehouseV3HomePage.vue",
        "frontend - Backoffice/src/modules/purchasing-v2/pages/PurchasingV2LauncherPage.vue",
        "frontend - Backoffice/src/modules/purchasing-v2/pages/PurchasingV2ExecutiveApprovalPage.vue",
        "frontend - Backoffice/src/modules/purchasing-v2/i06Routes.js",
        "frontend - Backoffice/src/modules/purchasing-v2/pages/PurchasingV2SotI09SubmissionsPage.vue",
    ];
    $actual = array_map(static fn (array $row): string => (string) ($row['path'] ?? ''),
        (array) ($data['target_files'] ?? []));
    if ($actual !== $targets) throw new RuntimeException('Target file manifest berubah.');
    $inventory = [
        "frontend - Backoffice/src/modules/purchasing-v2/v7I08ApprovalCards.mjs",
        "frontend - Backoffice/src/modules/purchasing-v2/v7I08ApprovalCards.test.mjs",
        "backend/tools/erp_v7_i08_apply.php",
        "APPLY_ERP_V7_I08_SAFE.ps1",
        "ERP_V7_I08/README_APPLY.md",
        "ERP_V7_I08/replacements.json",
    ];
    $sha = (array) ($manifest['sha256'] ?? []);
    if (array_keys($sha) !== $inventory) throw new RuntimeException('Daftar payload berubah.');
    foreach ($inventory as $relative) {
        $path = $root.'/'.$relative;
        if (!is_file($path) || is_link($path) || !hash_equals((string)$sha[$relative], (string) hash_file('sha256', $path))) {
            throw new RuntimeException('Checksum payload berubah: '.$relative);
        }
    }
    // I01-I07 and GA HF01 must already be installed, but no old files are copied by this ZIP.
    $dependencies = [
        'backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php',
        'backend/app/Services/PurchasingV2/FundRequestV2V7I05ChamberApprovalGate.php',
        'backend/app/Domain/PurchasingV2/FundRequestV2V7I06QueueContract.php',
        'backend/app/Domain/PurchasingV2/FundRequestV2V7I07FinanceEvidence.php',
        'frontend - Backoffice/src/modules/purchasing-v2/v7I02MatrixCatalog.mjs',
    ];
    foreach ($dependencies as $path) if (!is_file($root.'/'.$path)) {
        throw new RuntimeException('Patch I01-I07 belum lengkap: '.$path);
    }
    if (!str_contains((string)file_get_contents($root.'/'.$dependencies[0]), "'GENERAL_AFFAIR' => 'GA'")) {
        throw new RuntimeException('GA hotfix Executive/GA belum terpasang.');
    }
    if (!str_contains((string)file_get_contents($root.'/'.$dependencies[4]), "executiveLevel: 'GA'")) {
        throw new RuntimeException('Frontend GA hotfix belum terpasang.');
    }
    // I06 before I08: modes for PENGAJUAN and REIMBURSE in submissions view.
    $submission = $root.'/frontend - Backoffice/src/modules/purchasing-v2/pages/PurchasingV2SotI09SubmissionsPage.vue';
    if (!str_contains((string)file_get_contents($submission), "showPendingApprovals(mode='PENGAJUAN')")) {
        throw new RuntimeException('Pemeriksaan I06 frontend belum lulus; apply I06 terlebih dahulu.');
    }
    $total = 0; $pending = 0; $already = 0; $staged = [];
    foreach ((array)$data['target_files'] as $entry) {
        $relative=(string)($entry['path'] ?? '');
        if (!in_array($relative,$targets,true) || str_contains($relative,'..')) throw new RuntimeException('Target tidak sah.');
        $path = $root.'/'.$relative;
        if (!is_file($path) || is_link($path)) throw new RuntimeException('Target tidak ada/symlink: '.$relative);
        $original = file_get_contents($path);
        if (!is_string($original)) throw new RuntimeException('Tidak dapat membaca '.$relative);
        $updated = $original;
        if (!is_array($entry['replacements'] ?? null) || $entry['replacements']===[]) throw new RuntimeException('Hunk kosong.');
        foreach ($entry['replacements'] as $hunk) {
            $old=$hunk['old'] ?? null; $new=$hunk['new'] ?? null;
            if (!is_string($old)||!is_string($new)||$old===''||$new===''||$old===$new) throw new RuntimeException('Hunk invalid.');
            $o=substr_count($updated,$old); $n=substr_count($updated,$new);
            if ($o===1 && $n===0) { $updated = str_replace($old,$new,$updated); $pending++; }
            elseif ($n===1 && ($o===0 || ($o===1 && str_contains($new,$old)))) { $already++; }
            else throw new RuntimeException('CONFLICT '.$relative.' old='.$o.' new='.$n.'; no writes.');
            $total++;
        }
        if ($updated !== $original) $staged[$relative]=['before'=>$original,'after'=>$updated];
    }
    if ($total !== 30) throw new RuntimeException('Jumlah perubahan tidak cocok.');
    if ($pending > 0 && $already > 0) throw new RuntimeException('Partial patch detected; stop. Tidak overwrite patch sebelumnya.');
    echo "ERP V7 I08 PREFLIGHT PASS: {$total} hunks, {$pending} pending, {$already} already, ".count($staged)." files\n";
    if ($check || !$pending) { echo $pending ? "CHECK ONLY; no writes.\n" : "Already applied; no writes.\n"; exit(0); }
    $backupRoot = $root.'/.erp_v7_i08_backups/'.gmdate('Ymd_His').'_'.getmypid();
    $written=[];
    try {
        foreach ($staged as $relative=>$change) {
            $path = $root.'/'.$relative;
            if (!hash_equals(hash('sha256',$change['before']), (string)hash_file('sha256',$path))) {
                throw new RuntimeException('Concurrent modification: '.$relative);
            }
            $backup=$backupRoot.'/'.$relative;
            if (!is_dir(dirname($backup)) && !mkdir(dirname($backup),0770,true) && !is_dir(dirname($backup))) {
                throw new RuntimeException('Cannot create backup folder.');
            }
            if (file_put_contents($backup,$change['before'],LOCK_EX) !== strlen($change['before'])) {
                throw new RuntimeException('Backup failed: '.$relative);
            }
            $written[]=$relative;
            if (file_put_contents($path,$change['after'],LOCK_EX) !== strlen($change['after'])) {
                throw new RuntimeException('Apply failed: '.$relative);
            }
            echo 'PATCHED: '.$relative."\n";
        }
    } catch (Throwable $e) {
        foreach (array_reverse($written) as $relative) {
            $backup=$backupRoot.'/'.$relative;
            if (is_file($backup)) file_put_contents($root.'/'.$relative, (string)file_get_contents($backup),LOCK_EX);
        }
        throw new RuntimeException('Apply failed; rollback attempted: '.$e->getMessage(),0,$e);
    }
    echo "ERP V7 I08 APPLY PASS. Backup: {$backupRoot}\n";
} catch (Throwable $e) {
    fwrite(STDERR,"ERP V7 I08 ERROR: ".$e->getMessage()."\n");
    exit(1);
}
