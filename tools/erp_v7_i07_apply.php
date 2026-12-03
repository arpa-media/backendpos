<?php

declare(strict_types=1);

/** ERP V7 I07. Surgical, preflight, backup, idempotent, fail-closed. */
$root = dirname(__DIR__, 2);
$check = in_array('--check', $argv, true);
$apply = in_array('--apply', $argv, true);
if ($check === $apply) {
    fwrite(STDERR, "Usage: php backend/tools/erp_v7_i07_apply.php --check|--apply\n");
    exit(2);
}
try {
    $patchId = 'ERP-V7-I07-PRV2-FINANCE-HANDOFF';
    $folder = 'ERP_V7_I07';
    $manifest = json_decode((string) file_get_contents($root.'/'.$folder.'/MANIFEST.json'), true, 512, JSON_THROW_ON_ERROR);
    $data = json_decode((string) file_get_contents($root.'/'.$folder.'/replacements.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['patch_id'] ?? null) !== $patchId || ($data['patch_id'] ?? null) !== $patchId) {
        throw new RuntimeException('Manifest tidak sesuai patch I07.');
    }
    $targets = [
        "backend/app/Services/PurchasingV2/FundRequestV2GaReviewService.php",
        "backend/app/Services/PurchasingV2/FundRequestV2FinanceReviewerService.php",
        "backend/app/Services/PurchasingV2/FundRequestV2FinanceApproverService.php",
        "backend/app/Services/PurchasingV2/FundRequestV2ReimburseService.php",
        "backend/app/Services/PurchasingV2/FundRequestV2V6I05HandoffService.php"
];
    $actual = array_map(static fn (array $row): string => (string) ($row['path'] ?? ''),
        (array) ($data['target_files'] ?? []));
    if ($actual !== $targets) throw new RuntimeException('Daftar file target berbeda.');
    $inventory = [
        "backend/app/Domain/PurchasingV2/FundRequestV2V7I07FinanceEvidence.php",
        "backend/app/Services/PurchasingV2/FundRequestV2V7I07FinanceProofService.php",
        "backend/tools/erp_v7_i07_finance_smoke.php",
        "backend/tools/erp_v7_i07_apply.php",
        "APPLY_ERP_V7_I07_SAFE.ps1",
        "ERP_V7_I07/README_APPLY.md",
        "ERP_V7_I07/replacements.json"
];
    $sha = (array) ($manifest['sha256'] ?? []);
    if (array_keys($sha) !== $inventory) throw new RuntimeException('Daftar payload berubah.');
    foreach ($inventory as $name) {
        $path = $root.'/'.$name;
        if (!is_file($path) || is_link($path) || !hash_equals((string)$sha[$name], (string)hash_file('sha256', $path))) {
            throw new RuntimeException('Checksum payload tidak cocok: '.$name);
        }
    }
    // Requirements are cumulative. I07 is independently packaged but not a standalone replacement for I01-I06.
    $required = [
        'backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php',
        'backend/app/Domain/PurchasingV2/FundRequestV2V7I04ExecutiveTaskContract.php',
        'backend/app/Domain/PurchasingV2/FundRequestV2V7I06QueueContract.php',
        'backend/app/Services/PurchasingV2/FundRequestV2V7I05ChamberApprovalGate.php',
    ];
    foreach ($required as $file) if (!is_file($root.'/'.$file)) {
        throw new RuntimeException('Perlu I01-I06 sebelumnya: '.$file);
    }
    if (!str_contains((string)file_get_contents($root.'/'.$required[0]), "'GENERAL_AFFAIR' => 'GA'")) {
        throw new RuntimeException('Hotfix I02-HF01 GA -> GA belum terdeteksi.');
    }
    if (!str_contains((string)file_get_contents($root.'/backend/app/Services/PurchasingV2/FundRequestV2ReimburseService.php'), 'QueueContract::pendingForActor')) {
        throw new RuntimeException('I06 Reimburse queue belum terpasang.');
    }
    $staged=[]; $pending=0; $already=0; $total=0;
    foreach ((array)$data['target_files'] as $entry) {
        $relative=(string)($entry['path'] ?? '');
        if (!in_array($relative,$targets,true) || str_contains($relative,'..')) throw new RuntimeException('Invalid target.');
        $path=$root.'/'.$relative;
        if (!is_file($path) || is_link($path)) throw new RuntimeException('File target tidak ada/berbahaya: '.$relative);
        $original=file_get_contents($path);
        if (!is_string($original)) throw new RuntimeException('Target tidak terbaca: '.$relative);
        $updated=$original;
        if (!is_array($entry['replacements'] ?? null) || $entry['replacements'] === []) {
            throw new RuntimeException('Hunk kosong: '.$relative);
        }
        foreach ($entry['replacements'] as $hunk) {
            $old=$hunk['old'] ?? null; $new=$hunk['new'] ?? null;
            if (!is_string($old) || !is_string($new) || $old === '' || $old === $new) {
                throw new RuntimeException('Hunk tidak valid: '.$relative);
            }
            $a=substr_count($updated,$old); $b=substr_count($updated,$new);
            if ($a === 1 && $b === 0) { $updated=str_replace($old,$new,$updated); $pending++; }
            elseif ($b === 1 && ($a === 0 || ($a === 1 && str_contains($new,$old)))) { $already++; }
            else throw new RuntimeException('CONFLICT '.$relative.' old='.$a.' new='.$b.'; no writes.');
            $total++;
        }
        if ($updated !== $original) $staged[$relative]=['before'=>$original,'after'=>$updated];
    }
    if ($total !== 22) throw new RuntimeException('Jumlah hunk tidak sesuai.');
    if ($pending > 0 && $already > 0) throw new RuntimeException('Patch sebagian terpasang; stop, jangan timpa manual.');
    echo "ERP V7 I07 preflight PASS: hunks={$total}, pending={$pending}, already={$already}, files=".count($staged)."\n";
    if ($check || !$pending) {echo $pending ? "Check-only, no writes.\n" : "Already installed, no writes.\n"; exit(0);}
    $backupRoot=$root.'/.erp_v7_i07_backups/'.gmdate('Ymd_His').'_'.getmypid();
    $written=[];
    try {
        foreach ($staged as $relative=>$change) {
            $path=$root.'/'.$relative;
            if (!hash_equals(hash('sha256',$change['before']), (string)hash_file('sha256',$path))) {
                throw new RuntimeException('Concurrent modification: '.$relative);
            }
            $backup=$backupRoot.'/'.$relative;
            if (!is_dir(dirname($backup)) && !mkdir(dirname($backup),0770,true) && !is_dir(dirname($backup))) {
                throw new RuntimeException('Gagal membuat folder backup.');
            }
            if (file_put_contents($backup,$change['before'],LOCK_EX)!==strlen($change['before'])) {
                throw new RuntimeException('Backup gagal: '.$relative);
            }
            $written[]=$relative;
            if (file_put_contents($path,$change['after'],LOCK_EX)!==strlen($change['after'])) {
                throw new RuntimeException('Patch gagal: '.$relative);
            }
            echo 'PATCHED: '.$relative."\n";
        }
    } catch (Throwable $error) {
        foreach (array_reverse($written) as $relative) {
            $backup=$backupRoot.'/'.$relative;
            if (is_file($backup)) file_put_contents($root.'/'.$relative,(string)file_get_contents($backup),LOCK_EX);
        }
        throw new RuntimeException('Apply gagal; rollback sudah dicoba: '.$error->getMessage(),0,$error);
    }
    echo "ERP V7 I07 APPLY PASS. Backup: {$backupRoot}\n";
} catch (Throwable $error) {
    fwrite(STDERR,'ERP V7 I07 ERROR: '.$error->getMessage()."\n");
    exit(1);
}
