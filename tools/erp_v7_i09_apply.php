<?php

declare(strict_types=1);

/**
 * ERP V7 I09 surgical installer; CLI-only, verifies full payload and all hunks.
 * Never copies old source snapshots over files modified by earlier iterations.
 */
$root = dirname(__DIR__, 2);
$check = in_array('--check', $argv, true);
$apply = in_array('--apply', $argv, true);
try {
    if (PHP_SAPI !== 'cli' || ($check === $apply)) throw new RuntimeException('Gunakan --check atau --apply.');
    $patch = 'ERP-V7-I09-V17-HIERARCHY-RETIRE';
    $folder = 'ERP_V7_I09';
    $manifestPath = $root.'/'.$folder.'/MANIFEST.json';
    $manifest = json_decode((string)file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    $changes = json_decode((string)file_get_contents($root.'/'.$folder.'/replacements.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['patch_id']??null)!==$patch || ($changes['patch_id']??null)!==$patch) throw new RuntimeException('Patch ID tidak cocok.');
    $targets = [
        "backend/routes/v17_modules/02_chamber_access.php",
        "backend/routes/v17_modules/03_executive_hierarchy.php",
        "frontend - Backoffice/src/lib/accessMatrix.js",
    ];
    $actualTargets = array_map(static fn(array $r): string => (string)($r['path']??''), (array)($changes['target_files']??[]));
    if ($actualTargets !== $targets) throw new RuntimeException('Target file manifest tidak cocok.');
    $inventory = [
        "backend/app/Http/Middleware/ErpV7I09RetiredHierarchyEndpoint.php",
        "backend/database/migrations/2026_11_10_090900_erp_v7_i09_retire_v17_hierarchy_menus.php",
        "backend/tools/erp_v7_i09_smoke.php",
        "frontend - Backoffice/src/lib/erpV7I09Retirement.test.mjs",
        "ERP_V7_I09/replacements.json",
        "APPLY_ERP_V7_I09_SAFE.ps1",
        "ERP_V7_I09/README_APPLY.md",
        "backend/tools/erp_v7_i09_apply.php",
    ];
    $sha = (array)($manifest['sha256']??[]);
    if (array_keys($sha) !== $inventory) throw new RuntimeException('Inventory checksum manifest berbeda.');
    foreach ($inventory as $relative) {
        $p=$root.'/'.$relative;
        if (!is_file($p) || is_link($p) || !hash_equals((string)$sha[$relative],(string)hash_file('sha256',$p))) {
            throw new RuntimeException('Payload hilang/tidak valid: '.$relative);
        }
    }
    $deps = [
       'backend/app/Services/PurchasingV2/FundRequestV2V7I05ChamberApprovalGate.php',
       'frontend - Backoffice/src/modules/purchasing-v2/v7I08ApprovalCards.mjs',
       'backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php',
    ];
    foreach ($deps as $file) if (!is_file($root.'/'.$file)) {
        throw new RuntimeException('Dependency I01–I08 tidak ditemukan: '.$file);
    }
    if (!str_contains((string)file_get_contents($root.'/'.$deps[2]), "'GENERAL_AFFAIR' => 'GA'")) {
        throw new RuntimeException('Hotfix Executive/GA belum terpasang.');
    }
    $preflight=[];$pending=0;$already=0;
    foreach ((array)$changes['target_files'] as $entry) {
        $relative=(string)$entry['path'];
        if (!in_array($relative,$targets,true) || str_contains($relative,'..')) throw new RuntimeException('Target ilegal.');
        $path=$root.'/'.$relative;
        if (!is_file($path) || is_link($path)) throw new RuntimeException('File target hilang/symlink: '.$relative);
        $before=file_get_contents($path);
        if (!is_string($before)) throw new RuntimeException('Gagal membaca '.$relative);
        $after=$before;
        if (empty($entry['replacements']) || !is_array($entry['replacements'])) throw new RuntimeException('Tidak ada hunk.');
        foreach ($entry['replacements'] as $hunk) {
            $old=$hunk['old']??null;$new=$hunk['new']??null;
            if (!is_string($old)||!is_string($new)||$old===''||$new===''||$old===$new) throw new RuntimeException('Hunk invalid.');
            $a=substr_count($after,$old);$b=substr_count($after,$new);
            if ($a===1 && $b===0) { $after=str_replace($old,$new,$after);$pending++; }
            elseif ($b===1 && ($a===0 || ($a===1 && str_contains($new,$old)))) { $already++; }
            else { throw new RuntimeException('CONFLICT '.$relative.' old='.$a.' new='.$b.'; no writes.'); }
        }
        if ($after!==$before) $preflight[$relative]=['before'=>$before,'after'=>$after];
    }
    if ($pending>0 && $already>0) throw new RuntimeException('Partial install: some hunks present and others missing. No writes.');
    echo "ERP V7 I09 PREFLIGHT PASS: pending={$pending}, already={$already}, targets=".count($targets).".\\n";
    if ($check || $pending===0) { echo $pending===0 ? "Already applied.\\n" : "Check-only.\\n"; exit(0); }
    $backupRoot=$root.'/.erp_v7_i09_backups/'.gmdate('Ymd_His').'_'.getmypid();
    $written=[];
    try {
        foreach ($preflight as $relative=>$bytes) {
            $path=$root.'/'.$relative;
            if (!hash_equals(hash('sha256',$bytes['before']),(string)hash_file('sha256',$path))) throw new RuntimeException('Concurrent edit: '.$relative);
            $backup=$backupRoot.'/'.$relative;
            if (!is_dir(dirname($backup)) && !mkdir(dirname($backup),0770,true) && !is_dir(dirname($backup))) throw new RuntimeException('Backup mkdir failed.');
            if (file_put_contents($backup,$bytes['before'],LOCK_EX)!==strlen($bytes['before'])) throw new RuntimeException('Backup write failed.');
            $written[]=$relative;
            if (file_put_contents($path,$bytes['after'],LOCK_EX)!==strlen($bytes['after'])) throw new RuntimeException('Apply write failed.');
            echo 'PATCHED '.$relative."\n";
        }
    } catch (Throwable $exception) {
        foreach (array_reverse($written) as $relative) {
            $backup=$backupRoot.'/'.$relative;
            if (is_file($backup)) file_put_contents($root.'/'.$relative,(string)file_get_contents($backup),LOCK_EX);
        }
        throw new RuntimeException('Apply failed; rollback attempted: '.$exception->getMessage(),0,$exception);
    }
    echo "I09 APPLY PASS. Backup: {$backupRoot}\\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'ERP V7 I09 ERROR: '.$exception->getMessage()."\n");
    exit(1);
}
