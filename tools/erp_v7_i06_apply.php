<?php

declare(strict_types=1);

/** ERP V7 I06: fail-closed additive installer with preflight + backups. */
$root = dirname(__DIR__, 2);
$check = in_array('--check', $argv, true);
$apply = in_array('--apply', $argv, true);
if ($check === $apply) {
    fwrite(STDERR, "Usage: php backend/tools/erp_v7_i06_apply.php --check|--apply\n");
    exit(2);
}
try {
    $patchId = 'ERP-V7-I06-PRV2-QUEUES-MONITOR';
    $folder = 'ERP_V7_I06';
    $manifest = json_decode((string) file_get_contents($root.'/'.$folder.'/MANIFEST.json'), true, 512, JSON_THROW_ON_ERROR);
    $data = json_decode((string) file_get_contents($root.'/'.$folder.'/replacements.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['patch_id'] ?? '') !== $patchId || ($data['patch_id'] ?? '') !== $patchId) {
        throw new RuntimeException('ID mismatch / manifest not from I06.');
    }
    $targets = ['backend/app/Services/PurchasingV2/FundRequestV2ApprovalI01QueueService.php','backend/app/Services/PurchasingV2/FundRequestV2ExecutiveService.php','backend/app/Http/Controllers/Api/V1/PurchasingV2/FundRequestV2I06Controller.php','backend/app/Http/Controllers/Api/V1/PurchasingV2/FundRequestV2SotI09Controller.php','backend/app/Services/PurchasingV2/FundRequestV2ReimburseService.php','frontend - Backoffice/src/modules/purchasing-v2/pages/PurchasingV2SotI09SubmissionsPage.vue'];
    $actual = array_map(static fn (array $row): string => (string) ($row['path'] ?? ''),
        (array) ($data['target_files'] ?? []));
    if ($actual !== $targets) throw new RuntimeException('Unexpected target path/order.');
    $inventory = ['backend/app/Domain/PurchasingV2/FundRequestV2V7I06QueueContract.php','backend/tools/erp_v7_i06_queue_smoke.php','backend/tools/erp_v7_i06_apply.php','APPLY_ERP_V7_I06_SAFE.ps1','ERP_V7_I06/README_APPLY.md','ERP_V7_I06/replacements.json'];
    $sha = (array) ($manifest['sha256'] ?? []);
    if (array_keys($sha) !== $inventory) throw new RuntimeException('Unexpected payload inventory.');
    foreach ($inventory as $name) {
        $path = $root.'/'.$name;
        if (!is_file($path) || !hash_equals((string) $sha[$name], (string) hash_file('sha256', $path))) {
            throw new RuntimeException('Checksum payload mismatch: '.$name);
        }
    }
    // Fail closed: cumulative I01-I05 and HF01 GA scope required.
    $basePolicy = $root.'/backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php';
    $taskContract = $root.'/backend/app/Domain/PurchasingV2/FundRequestV2V7I04ExecutiveTaskContract.php';
    $approvalGate = $root.'/backend/app/Services/PurchasingV2/FundRequestV2V7I05ChamberApprovalGate.php';
    $matrixCatalog = $root.'/backend/app/Support/PurchasingV2/FundRequestV2V7I02MatrixCatalog.php';
    if (!is_file($basePolicy) || !is_file($taskContract) || !is_file($approvalGate) || !is_file($matrixCatalog)
        || !str_contains((string) file_get_contents($basePolicy), "'GENERAL_AFFAIR' => 'GA'")
        || !str_contains((string) file_get_contents($approvalGate), 'FundRequestV2V7I05ChamberApprovalGate')
        || !str_contains((string) file_get_contents($matrixCatalog), 'pur-v2-approval-chamber-')) {
        throw new RuntimeException('Need I01 + I02 + HF01 (GA) + I03 + I04 + I05 first.');
    }
    $staged = []; $pending = 0; $already = 0; $total = 0;
    foreach ((array) $data['target_files'] as $entry) {
        $relative = (string) ($entry['path'] ?? '');
        $path = $root.'/'.$relative;
        if (!is_file($path)) throw new RuntimeException('Target file not found: '.$relative);
        $original = file_get_contents($path);
        if (!is_string($original)) throw new RuntimeException('Unreadable target '.$relative);
        $updated = $original;
        if (!is_array($entry['replacements'] ?? null) || $entry['replacements'] === []) {
            throw new RuntimeException('Missing replacement hunks for '.$relative);
        }
        foreach ($entry['replacements'] as $hunk) {
            $old = $hunk['old'] ?? null; $new = $hunk['new'] ?? null;
            if (!is_string($old) || !is_string($new) || $old === '' || $old === $new) {
                throw new RuntimeException('Malformed hunk for '.$relative);
            }
            $a = substr_count($updated, $old); $b = substr_count($updated, $new);
            if ($a === 1 && $b === 0) { $updated = str_replace($old, $new, $updated); $pending++; }
            elseif ($b === 1 && ($a === 0 || ($a === 1 && str_contains($new, $old)))) { $already++; }
            else throw new RuntimeException('Conflict: '.$relative.' old='.$a.' new='.$b.'; no write.');
            $total++;
        }
        if ($updated !== $original) $staged[$relative] = ['before' => $original, 'after' => $updated];
    }
    if ($total !== 28) throw new RuntimeException('I06 replacement count mismatch.');
    if ($pending > 0 && $already > 0) throw new RuntimeException('Partial patch installed: no write, manual review needed.');
    echo "ERP V7 I06 preflight PASS: hunks={$total}; pending={$pending}; already={$already}; files=".count($staged)."\n";
    if ($check || $pending === 0) { echo $pending ? "Check-only; no writes.\n" : "Already installed; no writes.\n"; exit(0); }
    $backupRoot = $root.'/.erp_v7_i06_backups/'.gmdate('Ymd_His').'_'.getmypid();
    $written=[];
    try {
        foreach ($staged as $relative => $change) {
            $path = $root.'/'.$relative;
            if (!hash_equals(hash('sha256', $change['before']), (string) hash_file('sha256', $path))) {
                throw new RuntimeException('Concurrent modification: '.$relative);
            }
            $backup = $backupRoot.'/'.$relative;
            if (!is_dir(dirname($backup)) && !mkdir(dirname($backup), 0770, true) && !is_dir(dirname($backup))) {
                throw new RuntimeException('Cannot create backup directory.');
            }
            if (file_put_contents($backup, $change['before'], LOCK_EX) !== strlen($change['before'])) {
                throw new RuntimeException('Cannot backup '.$relative);
            }
            $written[] = $relative;
            if (file_put_contents($path, $change['after'], LOCK_EX) !== strlen($change['after'])) {
                throw new RuntimeException('Cannot patch '.$relative);
            }
            echo 'PATCHED: '.$relative."\n";
        }
    } catch (Throwable $e) {
        foreach (array_reverse($written) as $relative) {
            $file = $backupRoot.'/'.$relative;
            if (is_file($file)) file_put_contents($root.'/'.$relative, (string) file_get_contents($file), LOCK_EX);
        }
        throw new RuntimeException('I06 apply failed; rollback attempted: '.$e->getMessage(), 0, $e);
    }
    echo "ERP V7 I06 APPLY PASS; backups: {$backupRoot}\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'ERP V7 I06 ERROR: '.$e->getMessage()."\n");
    exit(1);
}
