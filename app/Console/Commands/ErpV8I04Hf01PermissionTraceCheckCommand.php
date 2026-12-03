<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Configuration and direct-pivot snapshot; no write operations. */
final class ErpV8I04Hf01PermissionTraceCheckCommand extends Command
{
    protected $signature = 'erp-v8:dana-i04hf01-trace-check {--user= : Target user ULID}';
    protected $description = 'Read-only: verify the targeted permission pivot writer trace is active';

    public function handle(): int
    {
        $id = trim((string) ($this->option('user') ?: config('erp_v8_permission_trace.user_id', '')));
        if (!preg_match('/^[0-9A-Za-z]{26}$/D', $id)) {
            $this->error('Gunakan --user=ULID atau konfigurasi ERP_V8_PERMISSION_TRACE_USER');
            return self::INVALID;
        }
        $pivot = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $model = (new User())->getMorphClass();
        $names = DB::table($pivot)
            ->join('permissions', 'permissions.id', '=', $pivot.'.permission_id')
            ->where($pivot.'.model_id', $id)
            ->where($pivot.'.model_type', $model)
            ->where('permissions.guard_name', 'web')
            ->where('permissions.name', 'like', 'purchasing_v2.approval.chamber.%')
            ->orderBy('permissions.name')->pluck('permissions.name')->all();
        $report = [
            'target_user' => $id,
            'configured_user_matches' => hash_equals($id, trim((string) config('erp_v8_permission_trace.user_id', ''))),
            'trace_enabled' => (bool) config('erp_v8_permission_trace.enabled', false),
            'provider_registered' => in_array(\App\Providers\ErpV8I04Hf01PermissionTraceProvider::class, config('app.providers', []), true)
                || $this->providerExistsInBootstrap(),
            'backend_root' => base_path(),
            'source' => 'READ_ONLY',
            'direct_approval_permissions' => array_values(array_map('strval', $names)),
        ];
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->warn('READ-ONLY: tidak membuat grant, task, approval, atau perubahan database.');
        return self::SUCCESS;
    }

    private function providerExistsInBootstrap(): bool
    {
        $path = base_path('bootstrap/providers.php');
        return is_file($path)
            && str_contains((string) file_get_contents($path), 'ErpV8I04Hf01PermissionTraceProvider::class');
    }
}
