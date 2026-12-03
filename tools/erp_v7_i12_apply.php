<?php

declare(strict_types=1);
/**
 * ERP V7 I12 - surgical, conflict-aware patch for SPV Data Squad modal.
 * Preflights every hunk and manifest before writing; preserves all other iterations.
 */
$root = dirname(__DIR__, 2);
$check = in_array('--check', $argv, true);
$apply = in_array('--apply', $argv, true);

try {
    if (PHP_SAPI !== 'cli' || $check === $apply) {
        throw new RuntimeException('Gunakan tepat satu opsi: --check atau --apply.');
    }
    $patch = 'ERP-V7-I12-SPV-DATA-SQUAD-MODAL';
    $folder = 'ERP_V7_I12';
    $manifest = json_decode((string) file_get_contents($root.'/'.$folder.'/MANIFEST.json'), true, 512, JSON_THROW_ON_ERROR);
    $replacements = json_decode((string) file_get_contents($root.'/'.$folder.'/replacements.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['patch_id'] ?? '') !== $patch || ($replacements['patch_id'] ?? '') !== $patch) {
        throw new RuntimeException('Identitas patch tidak cocok.');
    }

    $target = 'frontend - Backoffice/src/pages/spv/ErpV4I11SpvSquadPage.vue';
    $targets = $replacements['target_files'] ?? [];
    if (count($targets) !== 1 || ($targets[0]['path'] ?? '') !== $target) {
        throw new RuntimeException('Target patch tidak sesuai daftar izin.');
    }
    $hunks = $targets[0]['replacements'] ?? null;
    if (!is_array($hunks) || count($hunks) !== 9) {
        throw new RuntimeException('Jumlah hunk I12 tidak cocok.');
    }

    // Hashes intentionally exclude MANIFEST.json to avoid self-referential digest.
    $expected = [
        'APPLY_ERP_V7_I12_SAFE.ps1',
        'ERP_V7_I12/README_APPLY.md',
        'ERP_V7_I12/replacements.json',
        'backend/tools/erp_v7_i12_apply.php',
        'frontend - Backoffice/src/lib/spvV7I12DetailGuard.mjs',
        'frontend - Backoffice/src/lib/spvV7I12DetailGuard.test.mjs',
        'frontend - Backoffice/src/pages/spv/SpvV7I12SquadDetailModal.vue',
    ];
    if (array_keys((array) ($manifest['sha256'] ?? [])) !== $expected) {
        throw new RuntimeException('Inventaris manifest tidak cocok.');
    }
    foreach ($expected as $relative) {
        $path = $root.'/'.$relative;
        if (str_contains($relative, '..') || !is_file($path) || is_link($path)) {
            throw new RuntimeException('File baru tidak ditemukan/tidak valid: '.$relative);
        }
        if (!hash_equals((string) $manifest['sha256'][$relative], (string) hash_file('sha256', $path))) {
            throw new RuntimeException('Checksum gagal: '.$relative);
        }
    }

    // I12 must not swap the existing read-only and outlet-scoped SPV detail endpoint.
    foreach ([
        'backend/app/Http/Controllers/Api/V1/Spv/ErpV4I11SpvSquadController.php',
        'backend/routes/erp_v4_i11_spv_data_squad.php',
    ] as $dependency) {
        if (!is_file($root.'/'.$dependency)) throw new RuntimeException('Endpoint SPV belum tersedia: '.$dependency);
    }
    $path = $root.'/'.$target;
    if (!is_file($path) || is_link($path)) throw new RuntimeException('File halaman SPV tidak tersedia atau symlink.');
    $before = file_get_contents($path);
    if (!is_string($before)) throw new RuntimeException('Gagal membaca halaman SPV.');
    $after = $before;
    $pending = 0;
    $already = 0;
    foreach ($hunks as $hunk) {
        $old = $hunk['old'] ?? null;
        $new = $hunk['new'] ?? null;
        $label = $hunk['label'] ?? '?';
        if (!is_string($old) || !is_string($new) || $old === '' || $new === '' || $old === $new) {
            throw new RuntimeException('Hunk rusak: '.$label);
        }
        $oldCount = substr_count($after, $old);
        $newCount = substr_count($after, $new);
        if ($oldCount === 1 && $newCount === 0) {
            $after = str_replace($old, $new, $after);
            $pending++;
        } elseif ($newCount === 1 && ($oldCount === 0 || str_contains($new, $old))) {
            $already++;
        } else {
            throw new RuntimeException("CONFLICT hunk={$label}: old={$oldCount}, new={$newCount}. Tidak ada penulisan.");
        }
    }
    if ($pending !== 0 && $already !== 0) {
        throw new RuntimeException('Patch I12 terpasang sebagian. Hentikan agar perubahan sebelumnya tidak ditimpa.');
    }
    echo "ERP V7 I12 PREFLIGHT PASS: pending={$pending}, already={$already}, modified_file=1\n";
    if ($check || $pending === 0) {
        echo $pending === 0 ? "I12 sudah terpasang.\n" : "Check only. Belum ada file existing diubah.\n";
        exit(0);
    }
    if (!hash_equals(hash('sha256', $before), (string) hash_file('sha256', $path))) {
        throw new RuntimeException('File berubah selama preflight. Jalankan ulang.');
    }
    $backup = $root.'/.erp_v7_i12_backups/'.gmdate('Ymd_His').'_'.getmypid().'/'.$target;
    if (!is_dir(dirname($backup)) && !mkdir(dirname($backup), 0770, true) && !is_dir(dirname($backup))) {
        throw new RuntimeException('Tidak bisa membuat folder backup.');
    }
    if (file_put_contents($backup, $before, LOCK_EX) !== strlen($before)) {
        throw new RuntimeException('Backup tidak lengkap. File target tidak diubah.');
    }
    if (file_put_contents($path, $after, LOCK_EX) !== strlen($after)) {
        // Restore the only touched file if writing failed.
        file_put_contents($path, (string) file_get_contents($backup), LOCK_EX);
        throw new RuntimeException('Penulisan gagal. Rollback dicoba; periksa backup: '.$backup);
    }
    echo "ERP V7 I12 APPLY PASS. Backup: {$backup}\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'ERP V7 I12 ERROR: '.$e->getMessage()."\n");
    exit(1);
}
