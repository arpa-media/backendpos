<?php

declare(strict_types=1);

/** ERP V7 I14 - single-hunk, checksum-verified, fail-closed installer. */
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__, 2);
$mode = $argv[1] ?? '--check';
if (!in_array($mode, ['--check','--apply'], true)) {
    fwrite(STDERR,"Usage: php backend/tools/erp_v7_i14_apply.php --check|--apply\n");
    exit(2);
}
try {
    $folder = $root.'/ERP_V7_I14';
    $manifest = json_decode((string)file_get_contents($folder.'/MANIFEST.json'), true, 512, JSON_THROW_ON_ERROR);
    $spec = json_decode((string)file_get_contents($folder.'/replacements.json'), true, 512, JSON_THROW_ON_ERROR);
    $id = 'ERP-V7-I14-E2E-INTEGRATION-HARDENING';
    if (($manifest['patch_id'] ?? '') !== $id || ($spec['patch_id'] ?? '') !== $id) {
        throw new RuntimeException('Manifest/patch ID tidak sesuai.');
    }
    foreach ((array)($manifest['sha256'] ?? []) as $rel => $expected) {
        if ($rel !== 'APPLY_ERP_V7_I14_SAFE.ps1' && !str_starts_with($rel, 'ERP_V7_I14/') && !str_starts_with($rel, 'backend/')
            && !str_starts_with($rel, 'frontend - Backoffice/')) {
            throw new RuntimeException('Path checksum tidak diizinkan: '.$rel);
        }
        $file = $root.'/'.$rel;
        if (!is_file($file) || is_link($file) || !hash_equals((string)$expected, (string)hash_file('sha256',$file))) {
            throw new RuntimeException('File payload tidak cocok SHA256: '.$rel);
        }
    }
    foreach ([
        'backend/app/Services/PurchasingV2/FundRequestV2V7I05ChamberApprovalGate.php',
        'backend/app/Domain/PurchasingV2/FundRequestV2V7I07FinanceEvidence.php',
        'backend/app/Services/PurchasingV2/FundRequestV2V7I14EvidenceProjection.php',
        'frontend - Backoffice/src/lib/spvV7I13Punishment.mjs',
        'backend/app/Http/Middleware/ErpV7I10ReportOnlyGate.php',
    ] as $dep) if (!is_file($root.'/'.$dep)) throw new RuntimeException('Patch ERP V7 sebelumnya belum lengkap: '.$dep);
    $policy = (string)file_get_contents($root.'/backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php');
    if (!str_contains($policy,"'GENERAL_AFFAIR' => 'GA'")) throw new RuntimeException('I02-HF01 GA -> Executive/GA belum terpasang.');

    $targets = $spec['target_files'] ?? [];
    if (count($targets) !== 1 || ($targets[0]['path'] ?? '') !== 'backend/app/Services/PurchasingV2/FundRequestV2V7I07FinanceProofService.php') {
        throw new RuntimeException('Target patch tidak sesuai allowlist I14.');
    }
    $hunks = $targets[0]['replacements'] ?? [];
    if (count($hunks) !== 1 || ($hunks[0]['id'] ?? '') !== 'finance-evidence-complete-relations') {
        throw new RuntimeException('Hunk patch tidak valid.');
    }
    $old = $hunks[0]['old'] ?? null;
    $new = $hunks[0]['new'] ?? null;
    if (!is_string($old) || !is_string($new) || !$old || !$new || $old === $new) {
        throw new RuntimeException('Hunk kosong atau tidak valid.');
    }
    $rel = $targets[0]['path'];
    $target = $root.'/'.$rel;
    if (!is_file($target) || is_link($target)) throw new RuntimeException('Target existing hilang atau symlink.');
    $before = (string) file_get_contents($target);
    $oldCount = substr_count($before,$old);
    $newCount = substr_count($before,$new);
    if ($oldCount === 1 && $newCount === 0) {
        $after = str_replace($old,$new,$before);
        $pending = 1;
    } elseif ($oldCount === 0 && $newCount === 1) {
        $after = $before;
        $pending = 0;
    } else {
        throw new RuntimeException("Konflik I14: old={$oldCount} new={$newCount}. Tidak ada file diubah.");
    }
    echo 'I14 PREFLIGHT PASS, pending='.$pending.' already='.(1-$pending)."\n";
    if ($mode === '--check' || $pending === 0) {
        echo $pending ? "CHECK ONLY; file existing belum berubah.\n" : "I14 sudah terpasang; tidak ditulis ulang.\n";
        exit(0);
    }
    $backup = $root.'/.erp_v7_i14_backups/'.gmdate('Ymd_His').'_'.getmypid().'/'.$rel;
    if (!is_dir(dirname($backup)) && !mkdir(dirname($backup),0770,true) && !is_dir(dirname($backup))) {
        throw new RuntimeException('Tidak dapat membuat folder backup.');
    }
    if (file_put_contents($backup,$before,LOCK_EX) !== strlen($before)) {
        throw new RuntimeException('Backup gagal; source tidak diubah.');
    }
    if (!hash_equals(hash('sha256',$before),(string)hash_file('sha256',$target))) {
        throw new RuntimeException('Target berubah setelah preflight; source tidak diubah.');
    }
    $tmp = tempnam(dirname($target), '.erp_v7_i14_');
    if ($tmp === false) throw new RuntimeException('Gagal membuat file sementara.');
    try {
        if (file_put_contents($tmp,$after,LOCK_EX) !== strlen($after)) throw new RuntimeException('Gagal staging.');
        if (!rename($tmp,$target)) throw new RuntimeException('Gagal commit atomic rename.');
    } finally { if (is_file($tmp)) unlink($tmp); }
    echo "I14 APPLY PASS; backup: {$backup}\n";
} catch (Throwable $e) {
    fwrite(STDERR,"I14 ABORT: ".$e->getMessage()."\n");
    exit(3);
}
