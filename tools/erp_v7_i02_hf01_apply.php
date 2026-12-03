<?php

declare(strict_types=1);

/**
 * ERP V7 I02-HF01: conflict-safe, contextual, atomic replacements only.
 * Run from any working directory:
 *   php backend/tools/erp_v7_i02_hf01_apply.php --check
 *   php backend/tools/erp_v7_i02_hf01_apply.php --apply
 * No database queries, migrations, or chmod. Backup is kept under ERP_V7_I02_HF01/backups.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
$root = dirname(__DIR__, 2);
$docPath = $root . '/ERP_V7_I02_HF01/replacements.json';
if (!is_file($docPath)) { fwrite(STDERR, "[FAIL] Missing HF01 replacements.json; unzip the full package into project root.\n"); exit(2); }
try {
    $doc = json_decode((string) file_get_contents($docPath), true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $e) { fwrite(STDERR, "[FAIL] Invalid patch spec: {$e->getMessage()}\n"); exit(2); }
if (($doc['patch_id'] ?? '') !== 'ERP-V7-I02-HF01-GA-EXECUTIVE-LEVEL') {
    fwrite(STDERR, "[FAIL] Unexpected patch ID\n"); exit(2);
}
$targetAllowlist = [
    'backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php',
    'backend/tools/erp_v7_i01_policy_smoke.php',
    'backend/tests/Unit/PurchasingV2/FundRequestV2V7I01ApprovalPolicyTest.php',
    'backend/tools/erp_v7_i02_catalog_smoke.php',
    'frontend - Backoffice/src/modules/purchasing-v2/v7I02MatrixCatalog.mjs',
    'frontend - Backoffice/src/modules/purchasing-v2/v7I02MatrixCatalog.test.mjs',
];
$mode = $argv[1] ?? '--check';
if (!in_array($mode, ['--check', '--apply'], true)) {
    fwrite(STDERR, "Usage: php backend/tools/erp_v7_i02_hf01_apply.php [--check|--apply]\n"); exit(2);
}
$jobs = [];
$seen = [];
$failed = false;
foreach (($doc['target_files'] ?? []) as $entry) {
    $rel = $entry['path'] ?? '';
    if (!is_string($rel) || !in_array($rel, $targetAllowlist, true) || isset($seen[$rel])) {
        fwrite(STDERR, "[FAIL] Unexpected or repeated path: " . (string) $rel . "\n"); $failed=true; continue;
    }
    $seen[$rel] = true;
    $dest = $root . '/' . $rel;
    // The path must be a normal file already present from I01/I02.
    if (!is_file($dest) || is_link($dest)) {
        fwrite(STDERR, "[FAIL] Required file missing or symlink: $rel\n"); $failed=true; continue;
    }
    $source = file_get_contents($dest);
    if (!is_string($source)) { fwrite(STDERR, "[FAIL] Cannot read: $rel\n"); $failed=true; continue; }
    $updated = $source;
    foreach ($entry['replacements'] ?? [] as $hunk) {
        $old = $hunk['old'] ?? null;
        $new = $hunk['new'] ?? null;
        if (!is_string($old) || !is_string($new) || $old === '' || $new === '' || $old === $new) {
            fwrite(STDERR, "[FAIL] Invalid replacement: $rel\n"); $failed=true; break;
        }
        // Preserve the entire file except one unique anchored fragment. If a fragment
        // was already applied, skip it; if neither is found, stop without writing.
        $oldCount = substr_count($updated, $old);
        $newCount = substr_count($updated, $new);
        if ($oldCount === 1 && $newCount === 0) {
            $updated = str_replace($old, $new, $updated);
        } elseif ($oldCount === 0 && $newCount === 1) {
            // Already applied: idempotent.
        } else {
            fwrite(STDERR, "[CONFLICT] Unexpected source for: $rel (old=$oldCount, new=$newCount)\n");
            $failed=true; break;
        }
    }
    if (!$failed) {
        $jobs[] = ['rel'=>$rel,'path'=>$dest,'before'=>$source,'after'=>$updated,'sha'=>hash('sha256', $source)];
        echo ($updated === $source ? '[ALREADY] ' : '[PATCH]   ') . $rel . "\n";
    }
}
if (count($seen) !== count($targetAllowlist)) { fwrite(STDERR, "[FAIL] Incomplete target set\n"); $failed=true; }
if ($failed || count($jobs) !== count($targetAllowlist)) {
    fwrite(STDERR, "[ABORT] Zero application files changed. Review local edits before retrying.\n"); exit(3);
}
if ($mode === '--check') {
    echo "[CHECK PASS] All 6 target files compatible. No application files were modified.\n";
    exit(0);
}
$changes = array_values(array_filter($jobs, static fn (array $j): bool => $j['before'] !== $j['after']));
if (!$changes) { echo "[OK] HF01 already installed; 0 file changes.\n"; exit(0); }
// Recheck all sources just before writing. Never merge if changed concurrently.
foreach ($jobs as $job) {
    if (hash_file('sha256', $job['path']) !== $job['sha']) {
        fwrite(STDERR, "[ABORT] File changed during preflight: {$job['rel']}\n"); exit(3);
    }
}
$stamp = gmdate('Ymd_His') . '_' . bin2hex(random_bytes(4));
$backupRoot = $root . '/ERP_V7_I02_HF01/backups/' . $stamp;
$written = [];
try {
    // All backups first, preserving relative paths.
    foreach ($changes as $job) {
        $backup = $backupRoot . '/' . $job['rel'];
        if (!is_dir(dirname($backup)) && !mkdir(dirname($backup), 0775, true) && !is_dir(dirname($backup))) {
            throw new RuntimeException("Cannot create backup folder: {$job['rel']}");
        }
        if (file_put_contents($backup, $job['before'], LOCK_EX) !== strlen($job['before'])) {
            throw new RuntimeException("Cannot create backup: {$job['rel']}");
        }
    }
    // Atomic per-file rename + rollback on failure.
    foreach ($changes as $job) {
        if (hash_file('sha256', $job['path']) !== $job['sha']) {
            throw new RuntimeException("Concurrent edit: {$job['rel']}");
        }
        $tmp = tempnam(dirname($job['path']), '.v7hf01_');
        if ($tmp === false) throw new RuntimeException("Cannot stage: {$job['rel']}");
        try {
            if (file_put_contents($tmp, $job['after'], LOCK_EX) !== strlen($job['after'])) {
                throw new RuntimeException("Cannot write staged file: {$job['rel']}");
            }
            $perms = fileperms($job['path']);
            if ($perms !== false) @chmod($tmp, $perms & 0777);
            if (!rename($tmp, $job['path'])) throw new RuntimeException("Cannot replace: {$job['rel']}");
            $written[] = $job;
        } finally {
            if (is_file($tmp)) @unlink($tmp);
        }
    }
} catch (Throwable $e) {
    // Restore exact bytes from captured originals; do not remove backups.
    foreach (array_reverse($written) as $job) {
        file_put_contents($job['path'], $job['before'], LOCK_EX);
    }
    fwrite(STDERR, "[ABORT] {$e->getMessage()}. Written files restored. Backups: $backupRoot\n");
    exit(4);
}
echo "[INSTALLED] HF01 GA approval -> Executive/GA. " . count($changes) . " files updated.\n";
echo "[BACKUP] $backupRoot\n";
echo "[NEXT] php backend/tools/erp_v7_i02_hf01_smoke.php\n";
