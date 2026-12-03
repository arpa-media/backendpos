<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Support\PurchasingV2\I18ResetRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Clone-only reset executor. Signed immutable plan; conservative schema and FK checks;
 * child-first bounded DELETE without disabling foreign keys; resumable checkpoints.
 * Never schedules, exposes HTTP routes, or runs automatically.
 */
final class I18ResetExecutor
{
    private const CONFIRM = 'RESET PURCHASING V2 TRANSACTIONS';

    public function __construct(private readonly I18ResetInventory $inventory) {}

    public function prepare(array $options): array
    {
        $this->assertExecutionDestination();
        $period = $options['period'];
        $report = $this->inventory->inspect($options['scopes'], $period, 'exact');
        if ($report['blockers']) throw new RuntimeException('Preflight BLOCKED: '.implode(' | ', array_slice($report['blockers'], 0, 12)));
        $backup = $this->validateBackup((string)$options['backup_file'], (string)$options['backup_sha256']);
        $masterCounts = [];
        foreach ($this->inventory->catalog()['protected_master_tables'] as $master) {
            if (Schema::hasTable($master)) $masterCounts[$master] = (int) DB::table($master)->count();
        }
        $planId = 'I18-'.strtoupper(bin2hex(random_bytes(12)));
        $plan = [
            'plan_id' => $planId, 'created_at' => time(), 'environment' => $report['environment'],
            'database' => $report['database'], 'scope' => $report['scopes'], 'period' => $report['period'],
            'schema_sha256' => $report['schema_sha256'], 'catalog_version' => $report['catalog_version'],
            'catalog_sha256' => $this->catalogHash(),
            'selected_tables' => $report['selected_tables'], 'delete_order' => $report['delete_order'],
            'detaches' => $report['detaches'], 'initial_exact_counts' => array_map(static fn(array $row): int => (int)$row['exact_total_rows'], $report['tables']),
            'protected_master_initial_counts' => $masterCounts,
            'backup' => $backup, 'guard' => 'CLONE_ONLY_FULL_PERIOD',
        ];
        $this->writeNew($this->planPath($planId), $plan);
        return ['plan_id' => $planId, 'selected_tables' => count($report['selected_tables']),
            'estimated_total_rows' => array_sum($plan['initial_exact_counts']), 'backup' => $backup,
            'period' => $period, 'scope' => $options['scopes'], 'ready' => true,
            'plan_file' => $this->planPath($planId)];
    }

    public function execute(string $planId, string $confirm, array $ack, int $chunk, int $maxChunks = 0, bool $resume = false): array
    {
        $this->assertExecutionDestination();
        if ($confirm !== self::CONFIRM) throw new RuntimeException('Konfirmasi eksplisit tidak cocok.');
        foreach (['restore_tested', 'writers_stopped', 'autopost_stopped'] as $name) {
            if (($ack[$name] ?? false) !== true) throw new RuntimeException('Konfirmasi wajib belum diberikan: '.$name);
        }
        if ($chunk < 50 || $chunk > 1000 || $maxChunks < 0 || $maxChunks > 100000) throw new RuntimeException('chunk 50..1000 / max-chunks 0..100000.');
        $plan = $this->loadSigned($this->planPath($planId));
        $this->validatePlan($plan, $planId, $resume);
        $backup = $this->validateBackup($plan['backup']['path'], $plan['backup']['sha256']);
        if ($backup['sha256'] !== $plan['backup']['sha256']) throw new RuntimeException('Backup checksum berubah.');
        $lock = 'pur_v2_i18_'.substr(hash('sha256', $plan['database']), 0, 32);
        $acquired = DB::selectOne('SELECT GET_LOCK(?, 0) AS got_lock', [$lock]);
        if ((int)($acquired->got_lock ?? 0) !== 1) throw new RuntimeException('Reset lock DB sedang dipakai proses lain.');
        try {
            // Metadata check happens under exclusive advisory lock; external writers must also be stopped manually.
            $report = $this->inventory->inspect($plan['scope'], $plan['period'], 'estimate');
            if ($report['schema_sha256'] !== $plan['schema_sha256'] || $report['catalog_version'] !== $plan['catalog_version'] || $this->catalogHash() !== $plan['catalog_sha256']) {
                throw new RuntimeException('Schema/katalog berubah setelah prepare. Buat plan baru.');
            }
            if ($report['blockers']) throw new RuntimeException('FK/schema blocker muncul: '.implode(' | ', array_slice($report['blockers'], 0, 8)));
            $stateFile = $this->runPath($planId);
            if ($resume) {
                $state = $this->loadSigned($stateFile);
                if (($state['plan_id'] ?? null) !== $planId || !in_array($state['phase'] ?? '', ['paused','failed','running'], true)) {
                    throw new RuntimeException('Tidak ada checkpoint valid untuk resume.');
                }
                $state['phase'] = 'running';
            } else {
                if (File::exists($stateFile)) throw new RuntimeException('Run sudah ada. Gunakan --resume atau --status.');
                // Reject stale/changed data rather than deleting changes since --prepare.
                foreach ($plan['initial_exact_counts'] as $table => $expected) {
                    if ((int) DB::table($table)->count() !== (int)$expected) throw new RuntimeException('Row count drift pada '.$table.'; buat plan baru.');
                }
                foreach (($plan['protected_master_initial_counts'] ?? []) as $master => $expected) {
                    if ((int) DB::table($master)->count() !== (int)$expected) throw new RuntimeException('Master data berubah sejak prepare: '.$master);
                }
                $state = ['plan_id'=>$planId, 'phase'=>'running', 'detach_index'=>0, 'table_index'=>0,
                    'deleted_by_table'=>[], 'deleted_rows'=>0, 'detached_rows'=>0, 'last_error'=>null,
                    'started_at'=>now()->toIso8601String(), 'updated_at'=>now()->toIso8601String()];
                $this->writeNew($stateFile, $state);
            }
            $operations = 0;
            try {
                while ($state['detach_index'] < count($plan['detaches'])) {
                    $spec = $plan['detaches'][$state['detach_index']];
                    $ids = DB::table($spec['table'])->whereNotNull($spec['column'])->orderBy('id')->limit($chunk)->pluck('id')->all();
                    if (!$ids) {
                        $state['detach_index']++;
                        $this->saveState($stateFile, $state);
                        continue;
                    }
                    $n = DB::transaction(static fn(): int => DB::table($spec['table'])->whereIn('id',$ids)->whereNotNull($spec['column'])->update([$spec['column']=>null]), 1);
                    $state['detached_rows'] += $n;
                    $this->saveState($stateFile, $state);
                    $operations++;
                    if ($maxChunks > 0 && $operations >= $maxChunks) return $this->pause($stateFile, $state);
                }
                while ($state['table_index'] < count($plan['delete_order'])) {
                    $table = $plan['delete_order'][$state['table_index']];
                    $ids = DB::table($table)->orderBy('id')->limit($chunk)->pluck('id')->all();
                    if (!$ids) {
                        $state['table_index']++;
                        $this->saveState($stateFile, $state);
                        continue;
                    }
                    $n = DB::transaction(static fn(): int => DB::table($table)->whereIn('id',$ids)->delete(), 1);
                    $state['deleted_by_table'][$table] = ($state['deleted_by_table'][$table] ?? 0) + $n;
                    $state['deleted_rows'] += $n;
                    $this->saveState($stateFile, $state);
                    $operations++;
                    if ($maxChunks > 0 && $operations >= $maxChunks) return $this->pause($stateFile, $state);
                }
                $state['phase'] = 'complete_pending_verification';
                $this->saveState($stateFile, $state);
                $verification = $this->verify($planId);
                if (!$verification['zero']) throw new RuntimeException('Remaining rows setelah DELETE. Periksa hasil verify; run ditandai FAILED.');
                $state['phase'] = 'complete_verified_zero';
                $this->saveState($stateFile, $state);
                return $state;
            } catch (Throwable $e) {
                $state['phase'] = 'failed';
                $state['last_error'] = $e->getMessage();
                $this->saveState($stateFile, $state);
                throw $e;
            }
        } finally {
            DB::select('SELECT RELEASE_LOCK(?) AS released', [$lock]);
        }
    }

    public function verify(string $planId): array
    {
        $plan = $this->loadSigned($this->planPath($planId));
        $this->validatePlan($plan, $planId, true);
        $remaining = [];
        foreach ($plan['selected_tables'] as $table) {
            $n = (int) DB::table($table)->count();
            if ($n > 0) $remaining[$table] = $n;
        }
        $masterDrift = [];
        foreach (($plan['protected_master_initial_counts'] ?? []) as $master => $expected) {
            $actual = (int) DB::table($master)->count();
            if ($actual !== (int)$expected) $masterDrift[$master] = ['initial'=>(int)$expected, 'actual'=>$actual];
        }
        return ['plan_id' => $planId, 'zero' => !$remaining && !$masterDrift, 'remaining' => $remaining,
            'protected_master_drift' => $masterDrift,
            'protected_master_tables_checked'=>count($plan['protected_master_initial_counts'] ?? []),
            'checked_tables' => count($plan['selected_tables']), 'verified_at'=>now()->toIso8601String()];
    }

    public function status(string $planId): array
    {
        $state = $this->loadSigned($this->runPath($planId));
        if (($state['plan_id'] ?? null) !== $planId) throw new RuntimeException('Checkpoint ID mismatch.');
        return $state;
    }

    private function pause(string $file, array $state): array
    {
        $state['phase'] = 'paused';
        $this->saveState($file, $state);
        return $state;
    }

    private function saveState(string $path, array &$state): void
    {
        $state['updated_at'] = now()->toIso8601String();
        $this->replaceSigned($path, $state);
    }

    private function assertExecutionDestination(): void
    {
        if (config('purchasing_v2_i18.allow_execute', false) !== true) throw new RuntimeException('I18 executor OFF: PURCHASING_V2_I18_RESET_EXECUTION_ENABLED=false.');
        $database = (string) DB::connection()->getDatabaseName();
        if (!I18ResetRules::destinationAllowed(app()->environment(), $database)) {
            throw new RuntimeException('I18 eksekusi hanya pada APP_ENV=local/testing dan nama DB dengan _clone/_test/_sandbox.');
        }
        $host = strtolower((string)DB::connection()->getConfig('host'));
        if (!in_array($host, ['127.0.0.1','localhost','::1'], true)) {
            throw new RuntimeException('I18 eksekusi hanya pada DB host loopback, bukan host produksi/remote.');
        }
    }

    private function validatePlan(array $plan, string $id, bool $allowExpired = false): void
    {
        if (($plan['plan_id'] ?? null) !== $id || ($plan['guard'] ?? null) !== 'CLONE_ONLY_FULL_PERIOD') throw new RuntimeException('Plan tidak valid.');
        if (($plan['period']['mode'] ?? null) !== 'full' || $plan['database'] !== DB::connection()->getDatabaseName() || $plan['environment'] !== app()->environment()) {
            throw new RuntimeException('Plan salah database/environment/period.');
        }
        if (($plan['created_at'] ?? 0) > time() + 60 || (!$allowExpired && ($plan['created_at'] ?? 0) < time() - 86400)) throw new RuntimeException('Plan baru hanya berlaku 24 jam; untuk resume/verify checkpoint masih dapat digunakan.');
    }

    private function validateBackup(string $file, string $hash): array
    {
        if (!preg_match('/^[a-fA-F0-9]{64}$/D', $hash) || !is_file($file) || !is_readable($file)) throw new RuntimeException('Backup file dan sha256 wajib dan harus dapat dibaca.');
        $actual = hash_file('sha256', $file);
        if ($actual === false || !hash_equals(strtolower($hash), $actual)) throw new RuntimeException('SHA256 backup tidak cocok.');
        if (filesize($file) < 100) throw new RuntimeException('Backup terlalu kecil; periksa file.');
        return ['path' => realpath($file), 'sha256' => $actual, 'size_bytes' => filesize($file), 'verified_at'=>now()->toIso8601String()];
    }

    private function catalogHash(): string
    {
        return hash_file('sha256', base_path('resources/purchasing-v2/i18_reset_catalog.json'));
    }

    private function directory(): string
    {
        $folder = storage_path('app/erp-reset/i18');
        File::ensureDirectoryExists($folder, 0700);
        return $folder;
    }

    private function planPath(string $id): string
    {
        $this->validateId($id);
        return $this->directory().DIRECTORY_SEPARATOR.'plan_'.$id.'.json';
    }

    private function runPath(string $id): string
    {
        $this->validateId($id);
        return $this->directory().DIRECTORY_SEPARATOR.'run_'.$id.'.json';
    }

    private function validateId(string $id): void
    {
        if (!preg_match('/^I18-[A-F0-9]{24}$/D', $id)) throw new RuntimeException('Plan ID I18 tidak valid.');
    }

    private function key(): string
    {
        $key = (string)config('app.key');
        if (str_starts_with($key, 'base64:')) $key = (string)base64_decode(substr($key, 7), true);
        if (strlen($key) < 32) throw new RuntimeException('APP_KEY tidak cukup untuk menandatangani reset plan.');
        return hash('sha256', 'PURCHASING_V2_I18_RESET_PLAN_'.$key, true);
    }

    private function signed(array $data): string
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return json_encode(['data' => $data, 'mac' => hash_hmac('sha256', $body, $this->key())], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function loadSigned(string $file): array
    {
        // Windows NTFS may require renaming the old checkpoint out of the way.
        // A .previous is only used if a crash happened during that two-phase replacement.
        if (!File::exists($file) && File::exists($file.'.previous')) $file .= '.previous';
        if (!File::exists($file)) throw new RuntimeException('Signed plan/checkpoint tidak ditemukan: '.$file);
        $json = json_decode((string)File::get($file), true, 512, JSON_THROW_ON_ERROR);
        if (!isset($json['mac'], $json['data']) || !is_array($json['data'])) throw new RuntimeException('Format signed plan invalid.');
        $body = json_encode($json['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (!hash_equals(hash_hmac('sha256', $body, $this->key()), $json['mac'])) throw new RuntimeException('Signed plan/checkpoint diubah atau APP_KEY berubah.');
        return $json['data'];
    }

    private function writeNew(string $path, array $data): void
    {
        $handle = @fopen($path, 'x');
        if ($handle === false) throw new RuntimeException('Plan/checkpoint sudah ada: '.$path);
        try { fwrite($handle, $this->signed($data)); fflush($handle); } finally { fclose($handle); }
    }

    private function replaceSigned(string $path, array $data): void
    {
        $temp = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        if (file_put_contents($temp, $this->signed($data), LOCK_EX) === false) throw new RuntimeException('Gagal menyimpan checkpoint.');
        if (@rename($temp, $path)) return;
        // Windows fallback: keep a signed previous checkpoint until new one is installed.
        $previous = $path.'.previous';
        if (file_exists($previous) && !@unlink($previous)) throw new RuntimeException('Gagal membersihkan checkpoint lama.');
        if (!@rename($path, $previous)) throw new RuntimeException('Gagal memutar checkpoint lama.');
        if (!@rename($temp, $path)) {
            @rename($previous, $path);
            throw new RuntimeException('Gagal memasang checkpoint baru, pulihkan file previous bila perlu.');
        }
        @unlink($previous);
    }
}
