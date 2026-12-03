<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserAccessAssignment;
use App\Services\PurchasingV2\ErpV8I03Hf04ExecutivePermissionMatrix;
use App\Services\UserManagementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Read-only parity check: verifies installed shared sync hook and desired grants. */
final class ErpV8I03Hf04PermissionSyncCheckCommand extends Command
{
    protected $signature = 'erp-v8:dana-i03hf04-check {--user= : Existing user ULID} {--json : Machine-readable output}';
    protected $description = 'Read-only: compare expected Executive grants with direct Spatie and shared login sync hook';

    public function handle(ErpV8I03Hf04ExecutivePermissionMatrix $matrix): int
    {
        $id = trim((string) $this->option('user'));
        if (!preg_match('/^[0-9A-Za-z]{26}$/D', $id)) {
            $this->error('Gunakan --user=ULID yang valid.'); return self::INVALID;
        }
        $user = User::query()->find($id);
        if (!$user) { $this->error('User tidak ditemukan.'); return self::FAILURE; }
        $assignment = UserAccessAssignment::query()->where('user_id', $id)->limit(2)->get();
        $candidate = $assignment->count() === 1 ? $assignment->first() : null;
        $inspection = $matrix->inspect($candidate);
        $names = $inspection['desired'];
        $pivot = config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $morph = (new User())->getMorphClass();
        $current = DB::table($pivot)->join('permissions', 'permissions.id', '=', $pivot.'.permission_id')
            ->where($pivot.'.model_type', $morph)->where($pivot.'.model_id', $id)
            ->where('permissions.guard_name', 'web')
            ->where('permissions.name', 'like', 'purchasing_v2.approval.chamber.%')
            ->pluck('permissions.name')->map(fn ($v) => (string) $v)->all();
        $classFile = (new \ReflectionClass(UserManagementService::class))->getFileName();
        $fileContents = is_string($classFile) ? (string) file_get_contents($classFile) : '';
        $report = [
            'user' => $id,
            'assignment_count' => $assignment->count(),
            'guard' => config('auth.defaults.guard', 'web'),
            'hf03_hook_present' => str_contains($fileContents, 'ERP V8 I03 HF03'),
            'hf04_hook_present' => str_contains($fileContents, 'ERP V8 I03 HF04'),
            'matrix_status' => $inspection['status'],
            'identity' => $inspection['identity'],
            'matrix_checks' => $inspection['checks'],
            'desired' => $names,
            'current_direct_approval' => $current,
            'missing' => array_values(array_diff($names, $current)),
            'extra' => array_values(array_diff($current, $names)),
        ];
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->warn('READ-ONLY: tidak menjalankan sinkronisasi, grant, task atau approval.');
        return self::SUCCESS;
    }
}
