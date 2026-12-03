<?php

declare(strict_types=1);

/**
 * ERP V7 I05 — fail-closed installer for surgical changes to three existing
 * backend files. No migration, no legacy-PR fallback, no Android modifications.
 */
$root = dirname(__DIR__, 2);
$check = in_array('--check', $argv, true);
$apply = in_array('--apply', $argv, true);
if ($check === $apply) {
    fwrite(STDERR, "Usage: php backend/tools/erp_v7_i05_apply.php --check|--apply\n");
    exit(2);
}
try {
    $patchId = 'ERP-V7-I05-PRV2-CHAMBER-EXECUTIVE-APPROVAL';
    $manifest = json_decode((string) file_get_contents($root . '/ERP_V7_I05/MANIFEST.json'), true, 512, JSON_THROW_ON_ERROR);
    $data = json_decode((string) file_get_contents($root . '/ERP_V7_I05/replacements.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['patch_id'] ?? null) !== $patchId || ($data['patch_id'] ?? null) !== $patchId) {
        throw new RuntimeException('Patch manifest ID mismatch.');
    }
    $expected = [
        'backend/app/Services/PurchasingV2/FundRequestV2MatrixAccessService.php',
        'backend/app/Services/PurchasingV2/FundRequestV2V5I01ExecutiveScopeService.php',
        'backend/app/Services/PurchasingV2/FundRequestV2ApprovalI01QueueService.php',
    ];
    $names = array_map(static fn (array $row): string => (string) ($row['path'] ?? ''),
        (array) ($data['target_files'] ?? []));
    if ($names !== $expected) throw new RuntimeException('Unexpected target files / order.');
    if (count((array) ($manifest['sha256'] ?? [])) !== 6) {
        throw new RuntimeException('Manifest payload inventory incomplete.');
    }
    foreach ((array) $manifest['sha256'] as $relative => $hash) {
        if (!in_array($relative, [
            'ERP_V7_I05/replacements.json',
            'backend/app/Domain/PurchasingV2/FundRequestV2V7I05ChamberDecisionPolicy.php',
            'backend/app/Services/PurchasingV2/FundRequestV2V7I05ChamberApprovalGate.php',
            'backend/tools/erp_v7_i05_apply.php',
            'backend/tools/erp_v7_i05_policy_smoke.php',
            'APPLY_ERP_V7_I05_SAFE.ps1',
        ], true)) throw new RuntimeException('Unexpected payload path ' . $relative);
        $path = $root . '/' . $relative;
        if (!is_file($path) || !hash_equals((string) $hash, (string) hash_file('sha256', $path))) {
            throw new RuntimeException('Checksum paket I05 berbeda: ' . $relative);
        }
    }
    // Prerequisites must be present: no automatic fallbacks or destructive DB repair.
    $foundation = $root . '/backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php';
    $catalog = $root . '/backend/app/Support/PurchasingV2/FundRequestV2V7I02MatrixCatalog.php';
    $scope = $root . '/backend/app/Services/PurchasingV2/FundRequestV2V7I03DataScopeService.php';
    $executive = $root . '/backend/app/Services/PurchasingV2/FundRequestV2ExecutiveService.php';
    if (!is_file($foundation) || !is_file($catalog) || !is_file($scope) || !is_file($executive)
        || !str_contains((string) file_get_contents($foundation), "'GENERAL_AFFAIR' => 'GA'")
        || !str_contains((string) file_get_contents($catalog), 'pur-v2-approval-chamber-')
        || !str_contains((string) file_get_contents($executive), 'FundRequestV2V7I04ExecutiveTaskContract')) {
        throw new RuntimeException('Precondition: I01, I02, I02-HF01 (GA), I03 dan I04 wajib sudah diterapkan.');
    }
    $changes = []; $pending = 0; $already = 0; $total = 0;
    foreach ((array) $data['target_files'] as $entry) {
        $relative = (string) $entry['path'];
        $path = $root . '/' . $relative;
        if (!is_file($path)) throw new RuntimeException('Existing file not found: ' . $relative);
        $original = file_get_contents($path);
        if (!is_string($original)) throw new RuntimeException('Unable to read ' . $relative);
        $next = $original;
        if (!is_array($entry['replacements'] ?? null) || $entry['replacements'] === []) {
            throw new RuntimeException('No replacement hunks in ' . $relative);
        }
        foreach ($entry['replacements'] as $hunk) {
            $old = $hunk['old'] ?? null;
            $new = $hunk['new'] ?? null;
            if (!is_string($old) || !is_string($new) || $old === '' || $old === $new) {
                throw new RuntimeException('Malformed replacement hunk');
            }
            $a = substr_count($next, $old);
            $b = substr_count($next, $new);
            if ($a === 1 && $b === 0) { $next = str_replace($old, $new, $next); $pending++; }
            elseif ($a === 0 && $b === 1) { $already++; }
            else throw new RuntimeException("Conflict {$relative}; old={$a} new={$b}. No write.");
            $total++;
        }
        if ($next !== $original) $changes[$relative] = ['before' => $original, 'after' => $next];
    }
    if ($total !== 13) throw new RuntimeException('Unexpected hunk count ' . $total);
    if ($pending && $already) throw new RuntimeException('Partial installation detected, refusing to write.');
    echo "ERP V7 I05 preflight PASS: hunks={$total}; pending={$pending}; already={$already}; changed_files=" . count($changes) . "\n";
    if ($check || $pending === 0) {
        echo $pending ? "Check-only; no writes.\n" : "Already installed; no writes.\n";
        exit(0);
    }
    $backupRoot = $root . '/.erp_v7_i05_backups/' . gmdate('Ymd_His') . '_' . getmypid();
    $written = [];
    try {
        foreach ($changes as $relative => $change) {
            $path = $root . '/' . $relative;
            if (!hash_equals(hash('sha256', $change['before']), (string) hash_file('sha256', $path))) {
                throw new RuntimeException('Concurrent modification detected: ' . $relative);
            }
            $backup = $backupRoot . '/' . $relative;
            if (!is_dir(dirname($backup)) && !mkdir(dirname($backup), 0770, true) && !is_dir(dirname($backup))) {
                throw new RuntimeException('Failed creating backup folder.');
            }
            if (file_put_contents($backup, $change['before'], LOCK_EX) !== strlen($change['before'])) {
                throw new RuntimeException('Failed writing backup: ' . $relative);
            }
            $written[] = $relative;
            if (file_put_contents($path, $change['after'], LOCK_EX) !== strlen($change['after'])) {
                throw new RuntimeException('Failed writing patch: ' . $relative);
            }
            echo "PATCHED: {$relative}\n";
        }
    } catch (Throwable $failed) {
        foreach (array_reverse($written) as $relative) {
            $backup = $backupRoot . '/' . $relative;
            if (is_file($backup)) file_put_contents($root . '/' . $relative,
                (string) file_get_contents($backup), LOCK_EX);
        }
        throw new RuntimeException('Apply failed; backup rollback attempted: ' . $failed->getMessage(), 0, $failed);
    }
    echo "I05 APPLY PASS; backups stored in {$backupRoot}\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'ERP V7 I05 ERROR: ' . $error->getMessage() . "\n");
    exit(1);
}
