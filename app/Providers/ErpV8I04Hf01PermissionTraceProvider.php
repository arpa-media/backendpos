<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

/**
 * ERP V8 I04 HF01 — opt-in, read-only provenance instrumentation.
 * Listens to SQL writes only; does not execute writes or change grants.
 * When disabled it attaches no DB listener.
 */
final class ErpV8I04Hf01PermissionTraceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (!(bool) config('erp_v8_permission_trace.enabled', false)) {
            return;
        }
        $target = trim((string) config('erp_v8_permission_trace.user_id', ''));
        if (!preg_match('/^[0-9A-Za-z]{26}$/D', $target)) {
            Log::warning('ERP-V8-I04-HF01 trace disabled: invalid target ULID');
            return;
        }

        $pivotTable = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $tablePattern = '/\\b'.preg_quote($pivotTable, '/').'\\b/i';
        $touched = false;
        $events = 0;

        DB::listen(static function (QueryExecuted $query) use ($target, $tablePattern, &$touched, &$events): void {
            $sql = (string) $query->sql;
            if (!preg_match('/^\\s*(DELETE|INSERT|REPLACE|UPDATE|TRUNCATE)\\s+/i', $sql, $verb)
                || !preg_match($tablePattern, $sql)) {
                return;
            }
            $boundTarget = false;
            foreach ($query->bindings as $binding) {
                if (is_scalar($binding) && strcasecmp(trim((string) $binding), $target) === 0) {
                    $boundTarget = true;
                    break;
                }
            }
            $literalTarget = stripos($sql, $target) !== false;
            $potentialGlobal = preg_match('/^\\s*(TRUNCATE|DELETE\\s+FROM\\s+[`"a-z_]*model_has_permissions[`"]*\\s*;?\\s*$)/i', $sql) === 1;
            if (!$boundTarget && !$literalTarget && !$potentialGlobal) {
                return;
            }
            $touched = true;
            ++$events;
            $callers = [];
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 35) as $frame) {
                $file = (string) ($frame['file'] ?? '');
                if (!str_contains(str_replace(chr(92), '/', $file), '/app/')) {
                    continue;
                }
                if (str_contains($file, 'ErpV8I04Hf01PermissionTraceProvider')) {
                    continue;
                }
                $callers[] = basename($file).':'.(int) ($frame['line'] ?? 0).' '.
                    (string) ($frame['class'] ?? '').(string) ($frame['type'] ?? '').(string) ($frame['function'] ?? '');
                if (count($callers) >= 5) {
                    break;
                }
            }
            $actor = null;
            $path = null;
            if (!app()->runningInConsole()) {
                try {
                    $actor = (string) (auth()->id() ?? '');
                    $path = request()->path();
                } catch (\Throwable) {
                    // Logging must never alter an auth response.
                }
            }
            Log::warning('ERP-V8-I04-HF01 PERMISSION_PIVOT_WRITE', [
                'target_user_id' => $target,
                'operation' => strtoupper((string) $verb[1]),
                'sql_fingerprint' => substr(hash('sha256', $sql), 0, 20),
                'target_in_bindings' => $boundTarget,
                'source' => app()->runningInConsole() ? 'CLI' : 'HTTP',
                'actor_id' => $actor,
                'request_path' => $path,
                'pid' => getmypid(),
                'db_connection' => $query->connectionName,
                'caller_frames' => $callers,
            ]);
        });

        $this->app->terminating(static function () use ($target, $pivotTable, &$touched, &$events): void {
            if (!$touched) {
                return;
            }
            try {
                $names = DB::table($pivotTable)
                    ->join('permissions', 'permissions.id', '=', $pivotTable.'.permission_id')
                    ->where($pivotTable.'.model_id', $target)
                    ->where($pivotTable.'.model_type', (new \App\Models\User())->getMorphClass())
                    ->where('permissions.guard_name', 'web')
                    ->where('permissions.name', 'like', 'purchasing_v2.approval.chamber.%')
                    ->orderBy('permissions.name')
                    ->pluck('permissions.name')->map(static fn ($name): string => (string) $name)->all();
                Log::warning('ERP-V8-I04-HF01 PERMISSION_PIVOT_END_STATE', [
                    'target_user_id' => $target,
                    'write_events' => $events,
                    'direct_approval_permissions' => $names,
                    'pid' => getmypid(),
                ]);
            } catch (\Throwable $e) {
                Log::warning('ERP-V8-I04-HF01 end-state read failed', [
                    'exception' => get_class($e),
                ]);
            }
        });
    }
}
