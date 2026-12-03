<?php

declare(strict_types=1);
/** ERP V7 I11 - preflight all changes, prevent partial writes, backup + rollback. */
$root = dirname(__DIR__, 2);
$check = in_array('--check', $argv, true);
$apply = in_array('--apply', $argv, true);
try {
    if (PHP_SAPI !== 'cli' || $check === $apply) throw new RuntimeException('Gunakan salah satu --check atau --apply.');
    $patchId = 'ERP-V7-I11-SPV-KPI-SQUAD';
    $folder = 'ERP_V7_I11';
    $manifest = json_decode((string) file_get_contents($root.'/'.$folder.'/MANIFEST.json'), true, 512, JSON_THROW_ON_ERROR);
    $changes = json_decode((string) file_get_contents($root.'/'.$folder.'/replacements.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['patch_id'] ?? null) !== $patchId || ($changes['patch_id'] ?? null) !== $patchId) throw new RuntimeException('Patch ID mismatch.');
    $targets = ['frontend - Backoffice/src/router/index.js', 'backend/routes/spv_i12.php'];
    if (array_map(static fn ($row) => $row['path'] ?? '', $changes['target_files'] ?? []) !== $targets) throw new RuntimeException('Target file mismatch.');
    $expected = [
        'backend/app/Http/Controllers/Api/V1/Spv/SpvV7I11KpiSquadController.php',
        'backend/app/Support/Spv/ErpV7I11KpiAccessPolicy.php',
        'backend/database/migrations/2026_11_10_101100_erp_v7_i11_spv_kpi_access.php',
        'backend/routes/erp_v7_i11_spv_kpi.php',
        'backend/tools/erp_v7_i11_policy_smoke.php',
        'frontend - Backoffice/src/lib/spvV7I11KpiApi.js',
        'frontend - Backoffice/src/lib/spvV7I11KpiPolicy.mjs',
        'frontend - Backoffice/src/lib/spvV7I11KpiPolicy.test.mjs',
        'frontend - Backoffice/src/pages/spv/SpvV7I11KpiSquadPage.vue',
        'ERP_V7_I11/replacements.json',
        'ERP_V7_I11/README_APPLY.md',
        'APPLY_ERP_V7_I11_SAFE.ps1',
        'backend/tools/erp_v7_i11_apply.php',
    ];
    if (array_keys((array) ($manifest['sha256'] ?? [])) !== $expected) throw new RuntimeException('Manifest inventory tidak cocok.');
    foreach ($expected as $relative) {
        if (str_contains($relative, '..')) throw new RuntimeException('Invalid path.');
        $p = $root.'/'.$relative;
        if (!is_file($p) || is_link($p) || !hash_equals((string) $manifest['sha256'][$relative], (string) hash_file('sha256', $p))) throw new RuntimeException('Checksum gagal: '.$relative);
    }
    // Iteration dependencies are checked without modifying anything older.
    foreach ([
        'backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php',
        'frontend - Backoffice/src/pages/V7I10ReportOnlyHomePage.vue',
        'backend/app/Http/Middleware/ErpV7I09RetiredHierarchyEndpoint.php',
    ] as $dependency) if (!is_file($root.'/'.$dependency)) throw new RuntimeException('I01/I09/I10 dependency missing: '.$dependency);

    $beforeAfter = []; $pending = 0; $already = 0;
    foreach ($changes['target_files'] as $entry) {
        $relative = (string)($entry['path'] ?? '');
        if (!in_array($relative, $targets, true)) throw new RuntimeException('Illegal target: '.$relative);
        $path = $root.'/'.$relative;
        if (!is_file($path) || is_link($path)) throw new RuntimeException('Target hilang/symlink: '.$relative);
        $before = file_get_contents($path);
        if (!is_string($before)) throw new RuntimeException('Tidak bisa membaca: '.$relative);
        $after = $before;
        foreach ($entry['replacements'] ?? [] as $hunk) {
            $old = $hunk['old'] ?? null; $new = $hunk['new'] ?? null;
            if (!is_string($old) || !is_string($new) || $old === '' || $new === '' || $old === $new) throw new RuntimeException('Invalid hunk.');
            $a = substr_count($after, $old); $b = substr_count($after, $new);
            if ($a === 1 && $b === 0) { $after = str_replace($old, $new, $after); $pending++; }
            elseif ($b === 1 && ($a === 0 || ($a === 1 && str_contains($new, $old)))) $already++;
            else throw new RuntimeException("CONFLICT {$relative}: old={$a}, new={$b}; zero writes.");
        }
        if ($before !== $after) $beforeAfter[$relative] = ['before'=>$before,'after'=>$after];
    }
    if ($pending > 0 && $already > 0) throw new RuntimeException('Partial installation, tidak ada file diubah.');
    echo "I11 PREFLIGHT PASS: pending={$pending}, already={$already}, files=".count($targets)."\n";
    if ($check || $pending === 0) { echo $pending ? "Check only.\n" : "Sudah terpasang.\n"; exit(0); }
    $backupRoot = $root.'/.erp_v7_i11_backups/'.gmdate('Ymd_His').'_'.getmypid();
    $written = [];
    try {
        foreach ($beforeAfter as $relative => $bytes) {
            $path = $root.'/'.$relative;
            if (!hash_equals(hash('sha256', $bytes['before']), (string)hash_file('sha256', $path))) throw new RuntimeException('Concurrent edit: '.$relative);
            $backup = $backupRoot.'/'.$relative;
            if (!is_dir(dirname($backup)) && !mkdir(dirname($backup), 0770, true) && !is_dir(dirname($backup))) throw new RuntimeException('Gagal membuat backup.');
            if (file_put_contents($backup, $bytes['before'], LOCK_EX) !== strlen($bytes['before'])) throw new RuntimeException('Backup gagal.');
            $written[] = $relative;
            if (file_put_contents($path, $bytes['after'], LOCK_EX) !== strlen($bytes['after'])) throw new RuntimeException('Write gagal.');
            echo "PATCHED {$relative}\n";
        }
    } catch (Throwable $e) {
        foreach (array_reverse($written) as $relative) {
            $backup = $backupRoot.'/'.$relative;
            if (is_file($backup)) file_put_contents($root.'/'.$relative, (string)file_get_contents($backup), LOCK_EX);
        }
        throw new RuntimeException('Gagal apply, rollback dicoba: '.$e->getMessage(), 0, $e);
    }
    echo "I11 APPLY PASS. Backup: {$backupRoot}\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'ERP V7 I11 ERROR: '.$e->getMessage()."\n"); exit(1);
}
