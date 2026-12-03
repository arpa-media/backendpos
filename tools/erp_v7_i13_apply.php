<?php

declare(strict_types=1);
/** ERP V7 I13 - surgical, conflict-aware patch installer. */
$root = dirname(__DIR__, 2);
$check = in_array('--check', $argv, true);
$apply = in_array('--apply', $argv, true);
try {
    if (PHP_SAPI !== 'cli' || $check === $apply) throw new RuntimeException('Gunakan tepat satu opsi: --check atau --apply.');
    $folder = 'ERP_V7_I13';
    $id = 'ERP-V7-I13-SPV-PUNISHMENT-MODALS';
    $manifest = json_decode((string)file_get_contents($root.'/'.$folder.'/MANIFEST.json'), true, 512, JSON_THROW_ON_ERROR);
    $replacements = json_decode((string)file_get_contents($root.'/'.$folder.'/replacements.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['patch_id'] ?? '') !== $id || ($replacements['patch_id'] ?? '') !== $id) throw new RuntimeException('Patch ID tidak cocok.');
    $newFiles = [
        'APPLY_ERP_V7_I13_SAFE.ps1',
        'ERP_V7_I13/README_APPLY.md',
        'ERP_V7_I13/replacements.json',
        'backend/database/migrations/2026_11_10_113000_erp_v7_i13_spv_punishment_label.php',
        'backend/tools/erp_v7_i13_apply.php',
        'frontend - Backoffice/src/lib/spvV7I13Punishment.mjs',
        'frontend - Backoffice/src/lib/spvV7I13Punishment.test.mjs',
        'frontend - Backoffice/src/pages/spv/SpvV7I13PunishmentModal.vue',
    ];
    if (array_keys((array)($manifest['sha256'] ?? [])) !== $newFiles) throw new RuntimeException('Manifest checksum list tidak cocok.');
    foreach ($newFiles as $file) {
        $full = $root.'/'.$file;
        if (str_contains($file, '..') || !is_file($full) || is_link($full)) throw new RuntimeException('File patch tidak ditemukan/symlink: '.$file);
        if (!hash_equals((string)$manifest['sha256'][$file], (string)hash_file('sha256', $full))) throw new RuntimeException('File patch tidak cocok SHA-256: '.$file);
    }
    $targets = [
        'frontend - Backoffice/src/pages/spv/SpvI10HrPage.vue',
        'frontend - Backoffice/src/pages/spv/SpvV5I05SchedulePage.vue',
        'frontend - Backoffice/src/lib/portalConfig.js',
    ];
    if (($manifest['changed_existing'] ?? []) !== $targets) throw new RuntimeException('Manifest target berubah.');
    $entries = $replacements['target_files'] ?? [];
    if (!is_array($entries) || count($entries) !== count($targets)) throw new RuntimeException('Jumlah target tidak cocok.');
    foreach (['backend/routes/spv_i10_hr.php', 'backend/app/Http/Controllers/Api/V1/Spv/SpvI10HrController.php'] as $dep) {
        if (!is_file($root.'/'.$dep)) throw new RuntimeException('Dependency SPV tidak ada: '.$dep);
    }
    $before = []; $after = []; $pending = 0; $already = 0;
    foreach ($entries as $index => $entry) {
        $relative = $entry['path'] ?? '';
        if ($relative !== $targets[$index]) throw new RuntimeException('Target tidak sesuai daftar: '.$relative);
        $path = $root.'/'.$relative;
        if (!is_file($path) || is_link($path)) throw new RuntimeException('File existing tidak ditemukan/symlink: '.$relative);
        $original = file_get_contents($path);
        if (!is_string($original)) throw new RuntimeException('Gagal membaca: '.$relative);
        $before[$relative] = $original;
        $work = $original;
        $hunks = $entry['replacements'] ?? [];
        if (!is_array($hunks) || !$hunks) throw new RuntimeException('Hunks tidak ditemukan.');
        foreach ($hunks as $hunk) {
            $old = $hunk['old'] ?? null; $new = $hunk['new'] ?? null; $label = $hunk['label'] ?? '?';
            if (!is_string($old) || !is_string($new) || !$old || !$new || $old === $new) throw new RuntimeException('Hunk invalid: '.$label);
            $nOld = substr_count($work, $old); $nNew = substr_count($work, $new);
            if ($nOld === 1 && $nNew === 0) {
                $work = str_replace($old, $new, $work); $pending++;
            } elseif ($nNew === 1 && ($nOld === 0 || str_contains($new, $old))) {
                $already++;
            } else {
                throw new RuntimeException("CONFLICT file={$relative} hunk={$label}: old={$nOld} new={$nNew}. Tidak ada penulisan.");
            }
        }
        $after[$relative] = $work;
    }
    if ($pending && $already) throw new RuntimeException('Partial apply I13. Jangan mengubah file otomatis; periksa baseline.');
    echo "I13 PRECHECK PASS: pending={$pending}, already={$already}, files=3\n";
    if ($check || !$pending) { echo $pending ? "Check only, file existing belum diubah.\n" : "I13 sudah terpasang.\n"; exit(0); }
    $backupDir = $root.'/.erp_v7_i13_backups/'.gmdate('Ymd_His').'_'.getmypid();
    foreach ($before as $relative => $original) {
        $save = $backupDir.'/'.$relative;
        if (!is_dir(dirname($save)) && !mkdir(dirname($save), 0770, true) && !is_dir(dirname($save))) throw new RuntimeException('Tidak dapat membuat folder backup.');
        if (file_put_contents($save, $original, LOCK_EX) !== strlen($original)) throw new RuntimeException('Backup gagal, file existing belum diubah.');
    }
    foreach ($before as $relative => $original) {
        if (!hash_equals(hash('sha256', $original), (string)hash_file('sha256', $root.'/'.$relative))) throw new RuntimeException('File berubah setelah preflight: '.$relative);
    }
    $attempted = [];
    try {
        foreach ($after as $relative => $contents) {
            $attempted[] = $relative;
            if (file_put_contents($root.'/'.$relative, $contents, LOCK_EX) !== strlen($contents)) throw new RuntimeException('Gagal menulis '.$relative);
        }
    } catch (Throwable $writeError) {
        foreach (array_reverse($attempted) as $relative) {
            file_put_contents($root.'/'.$relative, $before[$relative], LOCK_EX);
        }
        throw $writeError;
    }
    echo "I13 APPLY PASS. Backup: {$backupDir}\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'ERP V7 I13 ERROR: '.$e->getMessage()."\n");
    exit(1);
}
