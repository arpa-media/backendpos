<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserAccessAssignment;
use App\Services\PurchasingV2\ErpV8I03Hf05ExecutiveSyncGuard;
use App\Services\UserManagementService;
use Illuminate\Console\Command;

/** Default is read-only. --exercise-sync explicitly runs the existing full sync. */
final class ErpV8I03Hf05SyncTraceCommand extends Command
{
    protected $signature = 'erp-v8:dana-i03hf05-trace {--user= : User ULID}
        {--exercise-sync : Explicitly run canonical full role/permission sync for this user}';
    protected $description = 'Trace executive approval direct grants before/after canonical synchronization';

    public function handle(ErpV8I03Hf05ExecutiveSyncGuard $guard, UserManagementService $service): int
    {
        $id = trim((string) $this->option('user'));
        if (!preg_match('/^[0-9A-Za-z]{26}$/D', $id)) {
            $this->error('Gunakan --user=ULID.'); return self::INVALID;
        }
        $user = User::query()->find($id);
        if (!$user) { $this->error('User tidak ditemukan.'); return self::FAILURE; }
        $assignments = UserAccessAssignment::query()->where('user_id', $id)->limit(2)->get();
        if ($assignments->count() !== 1) {
            $this->error('Fail closed: assignment bukan tepat satu.'); return self::FAILURE;
        }
        $assignment = $assignments->first();
        $before = $guard->inspect($user, $assignment);
        $report = [
            'command' => 'ERP-V8-I03-HF05',
            'user' => $id,
            'execution' => $this->option('exercise-sync') ? 'EXERCISE_SYNC' : 'READ_ONLY',
            'php_sapi' => PHP_SAPI,
            'backend_root' => base_path(),
            'service_source' => (new \ReflectionClass(UserManagementService::class))->getFileName(),
            'guard_source' => (new \ReflectionClass(ErpV8I03Hf05ExecutiveSyncGuard::class))->getFileName(),
            'before' => $before,
        ];
        if ($this->option('exercise-sync')) {
            if (!$before['active'] || ($before['matrix_status'] ?? '') !== 'OK') {
                $this->error('NO_SYNC: Matrix/identity/guard tidak valid.'); return self::FAILURE;
            }
            try {
                $result = $service->syncUserPermissions($user);
                $report['sync_returned_approvals'] = array_values(array_filter(
                    $result['permissions'] ?? [],
                    static fn ($p) => str_starts_with((string) $p, 'purchasing_v2.approval.chamber.')
                ));
            } catch (\Throwable $e) {
                $report['sync_error'] = get_class($e) . ': ' . $e->getMessage();
            }
            $report['after'] = $guard->inspect($user->fresh() ?: $user, $assignment);
        }
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if (!$this->option('exercise-sync')) {
            $this->warn('READ-ONLY. Gunakan --exercise-sync hanya bila siap menjalankan sinkronisasi role+permission user ini.');
        } else {
            $this->warn('Perintah ini menjalankan UserManagementService::syncUserPermissions() untuk user yang dipilih.');
        }
        return isset($report['sync_error']) || (isset($report['after']) && $report['after']['missing'] !== [])
            ? self::FAILURE : self::SUCCESS;
    }
}
