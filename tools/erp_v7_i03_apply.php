<?php

declare(strict_types=1);

/**
 * ERP V7 I03 standalone conflict-checked narrow-hunk installer.
 * --check: validate without writing; --apply: backup and write changes.
 * Never overwrites I01/I02/HF files or performs DB updates.
 */
$root = dirname(__DIR__, 2);
$check = in_array('--check', $argv, true);
$apply = in_array('--apply', $argv, true);
if ($check === $apply) {
    fwrite(STDERR, "Usage: php backend/tools/erp_v7_i03_apply.php --check|--apply\n");
    exit(2);
}
try {
    $manifest = json_decode((string) file_get_contents($root . '/ERP_V7_I03/MANIFEST.json'), true, 512, JSON_THROW_ON_ERROR);
    $data = json_decode((string) file_get_contents($root . '/ERP_V7_I03/replacements.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['patch_id'] ?? '') !== 'ERP-V7-I03-PRV2-SCOPE-REWRITE'
        || ($data['patch_id'] ?? '') !== $manifest['patch_id']) {
        throw new RuntimeException('Manifest/replacements patch ID tidak sesuai.');
    }
    $files = (array) ($manifest['sha256'] ?? []);
    foreach ($files as $relative => $expectedHash) {
        $path = $root . '/' . $relative;
        if (!is_file($path) || !hash_equals((string) $expectedHash, hash_file('sha256', $path))) {
            throw new RuntimeException('SHA256 file I03 tidak sesuai: ' . $relative);
        }
    }
    $foundation = $root . '/backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php';
    $catalog = $root . '/backend/app/Support/PurchasingV2/FundRequestV2V7I02MatrixCatalog.php';
    if (!is_file($foundation) || !is_file($catalog)
        || !str_contains((string) file_get_contents($foundation), "'GENERAL_AFFAIR' => 'GA'")) {
        throw new RuntimeException('I01/I02 dan I02-HF01 (GA -> Executive GA) wajib terpasang.');
    }
    $updates = [];
    $total = 0; $already = 0; $pending = 0;
    foreach ((array) ($data['target_files'] ?? []) as $entry) {
        $relative = (string) ($entry['path'] ?? '');
        if (!preg_match('~^backend/app/Services/PurchasingV2/[A-Za-z0-9]+\.php$~D', $relative)) {
            throw new RuntimeException('Target file tidak diizinkan: ' . $relative);
        }
        $path = $root . '/' . $relative;
        if (!is_file($path)) throw new RuntimeException('File existing tidak ditemukan: ' . $relative);
        $original = file_get_contents($path);
        if (!is_string($original)) throw new RuntimeException('Tidak bisa membaca: ' . $relative);
        $next = $original;
        foreach ((array) ($entry['replacements'] ?? []) as $hunk) {
            $old = (string) ($hunk['old'] ?? '');
            $new = (string) ($hunk['new'] ?? '');
            if ($old === '' || $old === $new) throw new RuntimeException('Hunk tidak valid: ' . $relative);
            $oldCount = substr_count($next, $old);
            $newCount = substr_count($next, $new);
            if ($oldCount === 1 && $newCount === 0) {
                $next = str_replace($old, $new, $next);
                $pending++;
            } elseif ($oldCount === 0 && $newCount === 1) {
                $already++;
            } else {
                throw new RuntimeException('Konflik / duplikat hunk: ' . $relative
                    . ' (old=' . $oldCount . ', new=' . $newCount . ')');
            }
            $total++;
        }
        if ($next !== $original) $updates[$relative] = ['before' => $original, 'after' => $next];
    }
    if ($already > 0 && $pending > 0) {
        throw new RuntimeException('Patch terpasang sebagian. Hentikan dan evaluasi manual; tidak akan meneruskan instalasi parsial.');
    }
    if ($total !== 16) throw new RuntimeException('Jumlah hunk I03 berubah, instalasi dibatalkan.');
    echo "I03 preflight OK: $total hunks; pending=$pending; already=$already; files_to_update=" . count($updates) . "\n";
    if ($check || $pending === 0) {
        echo $pending === 0 ? "I03 sudah terpasang (idempotent).\n" : "CHECK PASS: tidak ada file yang diubah.\n";
        exit(0);
    }
    $backupRoot = $root . '/.erp_v7_i03_backups/' . gmdate('Ymd_His') . '_' . getmypid();
    $written = [];
    try {
        foreach ($updates as $relative => $change) {
            $source = $root . '/' . $relative;
            if (!hash_equals(hash('sha256', $change['before']), hash_file('sha256', $source))) {
                throw new RuntimeException('File berubah ketika proses instalasi: ' . $relative);
            }
            $backup = $backupRoot . '/' . $relative;
            if (!is_dir(dirname($backup)) && !mkdir(dirname($backup), 0770, true) && !is_dir(dirname($backup))) {
                throw new RuntimeException('Gagal buat backup untuk ' . $relative);
            }
            if (file_put_contents($backup, $change['before'], LOCK_EX) !== strlen($change['before'])) {
                throw new RuntimeException('Gagal backup: ' . $relative);
            }
            $written[] = $relative;
            if (file_put_contents($source, $change['after'], LOCK_EX) !== strlen($change['after'])) {
                throw new RuntimeException('Gagal tulis: ' . $relative);
            }
            echo "PATCHED " . $relative . "\n";
        }
    } catch (Throwable $failure) {
        foreach (array_reverse($written) as $relative) {
            $backup = $backupRoot . '/' . $relative;
            if (is_file($backup)) file_put_contents($root . '/' . $relative, (string) file_get_contents($backup), LOCK_EX);
        }
        throw new RuntimeException('Installer gagal; rollback best-effort dari backup. ' . $failure->getMessage(), 0, $failure);
    }
    echo "I03 APPLY PASS. Backup: " . $backupRoot . "\n";
    echo "Jalankan php artisan optimize:clear dan pengujian staging.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "ERP V7 I03 ERROR: " . $error->getMessage() . "\n");
    exit(1);
}
