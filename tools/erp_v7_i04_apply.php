<?php

declare(strict_types=1);

/** ERP V7 I04: fail-closed, narrow replacements, backup + conflict check. */
$root = dirname(__DIR__, 2);
$check = in_array('--check', $argv, true);
$apply = in_array('--apply', $argv, true);
if ($check === $apply) {
    fwrite(STDERR, "Usage: php backend/tools/erp_v7_i04_apply.php --check|--apply\n");
    exit(2);
}
try {
    $manifest = json_decode((string) file_get_contents($root . '/ERP_V7_I04/MANIFEST.json'), true, 512, JSON_THROW_ON_ERROR);
    $data = json_decode((string) file_get_contents($root . '/ERP_V7_I04/replacements.json'), true, 512, JSON_THROW_ON_ERROR);
    $expectedId = 'ERP-V7-I04-PRV2-EXECUTIVE-TASKS';
    if (($manifest['patch_id'] ?? null) !== $expectedId || ($data['patch_id'] ?? null) !== $expectedId) {
        throw new RuntimeException('Patch ID mismatch.');
    }
    foreach ((array) ($manifest['sha256'] ?? []) as $relative => $expectedHash) {
        if (!preg_match('~^(backend/(app/Domain/PurchasingV2|tools)/|ERP_V7_I04/|APPLY_ERP_V7_I04_SAFE\\.ps1$)~', $relative)) {
            throw new RuntimeException('Manifest contains unexpected path.');
        }
        $path = $root . '/' . $relative;
        if (!is_file($path) || !hash_equals((string) $expectedHash, (string) hash_file('sha256', $path))) {
            throw new RuntimeException('Hash ZIP payload tidak cocok: ' . $relative);
        }
    }
    // I03/HF01/earlier catalog must be installed and intact before wiring I04.
    $foundation = $root . '/backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php';
    $catalog = $root . '/backend/app/Support/PurchasingV2/FundRequestV2V7I02MatrixCatalog.php';
    $scope = $root . '/backend/app/Services/PurchasingV2/FundRequestV2MatrixAccessService.php';
    if (!is_file($foundation) || !is_file($catalog) || !is_file($scope)
        || !str_contains((string) file_get_contents($foundation), "'GENERAL_AFFAIR' => 'GA'")
        || !str_contains((string) file_get_contents($scope), 'FundRequestV2V7I03DataScopeService')) {
        throw new RuntimeException('Pasang I01, I02, I02-HF01, dan I03 lebih dahulu. GA harus Executive/GA.');
    }
    $changes = [];
    $pending = 0; $already = 0; $total = 0;
    foreach ((array) ($data['target_files'] ?? []) as $entry) {
        $relative = (string) ($entry['path'] ?? '');
        if (!preg_match('~^backend/app/Services/PurchasingV2/[A-Za-z0-9]+\\.php$~D', $relative)) {
            throw new RuntimeException('Tidak boleh mengubah file: ' . $relative);
        }
        $source = $root . '/' . $relative;
        if (!is_file($source)) throw new RuntimeException('File existing tidak tersedia: ' . $relative);
        $original = file_get_contents($source);
        if (!is_string($original)) throw new RuntimeException('Read failed: ' . $relative);
        $next = $original;
        foreach ((array) ($entry['replacements'] ?? []) as $hunk) {
            $old = (string) ($hunk['old'] ?? '');
            $new = (string) ($hunk['new'] ?? '');
            if ($old === '' || $old === $new) throw new RuntimeException('Invalid hunk.');
            $a = substr_count($next, $old);
            $b = substr_count($next, $new);
            if ($a === 1 && $b === 0) { $next = str_replace($old, $new, $next); $pending++; }
            elseif ($a === 0 && $b === 1) { $already++; }
            else throw new RuntimeException("Conflict {$relative} old={$a} new={$b}");
            $total++;
        }
        if ($next !== $original) $changes[$relative] = ['before' => $original, 'after' => $next];
    }
    if ($total !== 9) throw new RuntimeException('Unexpected replacement count: ' . $total);
    if ($pending && $already) throw new RuntimeException('Partial installation detected; no write.');
    echo "I04 preflight PASS: hunks={$total} pending={$pending} already={$already} changed_files=" . count($changes) . "\n";
    if ($check || $pending === 0) { echo $pending ? "Check only, no changes.\n" : "Already applied (idempotent).\n"; exit(0); }
    // Prevent any application if the filesystem changed after preflight.
    $backupRoot = $root . '/.erp_v7_i04_backups/' . gmdate('Ymd_His') . '_' . getmypid();
    $written = [];
    try {
        foreach ($changes as $relative => $change) {
            $path = $root . '/' . $relative;
            if (!hash_equals(hash('sha256', $change['before']), (string) hash_file('sha256', $path))) {
                throw new RuntimeException('Concurrent file modification: ' . $relative);
            }
            $dest = $backupRoot . '/' . $relative;
            if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0770, true) && !is_dir(dirname($dest))) {
                throw new RuntimeException('Cannot create backup directory.');
            }
            if (file_put_contents($dest, $change['before'], LOCK_EX) !== strlen($change['before'])) {
                throw new RuntimeException('Backup failed: ' . $relative);
            }
            $written[] = $relative;
            if (file_put_contents($path, $change['after'], LOCK_EX) !== strlen($change['after'])) {
                throw new RuntimeException('Patch write failed: ' . $relative);
            }
            echo "PATCHED: {$relative}\n";
        }
    } catch (Throwable $failure) {
        foreach (array_reverse($written) as $relative) {
            $backup = $backupRoot . '/' . $relative;
            if (is_file($backup)) file_put_contents($root . '/' . $relative, (string) file_get_contents($backup), LOCK_EX);
        }
        throw new RuntimeException('Install failed; backup rollback attempted. ' . $failure->getMessage(), 0, $failure);
    }
    echo "I04 APPLY PASS. Backup: {$backupRoot}\n";
} catch (Throwable $error) {
    fwrite(STDERR, "ERP V7 I04 ERROR: " . $error->getMessage() . "\n");
    exit(1);
}
