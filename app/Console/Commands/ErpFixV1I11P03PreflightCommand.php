<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Security\ErpFixV1I11P03MatrixDecision;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;

/** Read-only route inventory: DOES NOT reconcile Matrix or touch Spatie. */
final class ErpFixV1I11P03PreflightCommand extends Command
{
    protected $signature = 'erp-fix:i11-p03-preflight';

    protected $description = 'Read-only exact-route P03 Matrix canary readiness';

    public function handle(ErpFixV1I11P03MatrixDecision $decision): int
    {
        try {
            $mode = $decision->mode();
            $configured = $decision->configuredSignatures();
            $found = [];
            $missing = [];

            foreach ($configured as $signature) {
                [$method, $uri] = explode(' ', $signature, 2);
                $matching = [];
                foreach (Route::getRoutes() as $route) {
                    if ($route->uri() !== $uri || ! in_array($method, $route->methods(), true)) {
                        continue;
                    }
                    $gates = array_values(array_filter($route->gatherMiddleware(), static function ($middleware): bool {
                        return is_string($middleware)
                            && (str_starts_with($middleware, 'permission:')
                                || str_starts_with($middleware, 'permission_or_snapshot:'));
                    }));
                    if ($gates === []) {
                        continue;
                    }
                    $matching[] = ['method' => $method, 'uri' => $uri, 'gates' => $gates];
                }
                if ($matching === []) {
                    $missing[] = $signature;
                } else {
                    array_push($found, ...$matching);
                }
            }

            $guardOk = config('auth.defaults.guard') === 'web'
                && is_array(config('auth.guards.web'))
                && ! (bool) config('permission.teams', false);
            $status = $mode === 'off' ? 'NOT_ARMED'
                : ($guardOk && $configured !== [] && $missing === []
                    ? 'READY_FOR_STAGING_HTTP_TESTS' : 'SAFE_STOP_INVALID_CANARY');
            $output = [
                'contract' => 'ERP-FIX-V1-I11-P03',
                'mode' => 'READ_ONLY',
                'runtime_mode' => $mode,
                'status' => $status,
                'production_readiness' => 'BLOCKED_PENDING_HTTP_NEGATIVE_TESTS',
                'default_guard_web_and_teams_disabled' => $guardOk,
                'configured_route_signatures' => $configured,
                'protected_routes' => $found,
                'missing_or_ungated_routes' => $missing,
                'spatie_role_pivots_changed' => 0,
                'database_writes' => 0,
                'note' => 'Canary only: Matrix denies stale Spatie grants on exact selected routes; POS untouched unless explicitly selected.',
            ];
            $this->line(json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return $status === 'SAFE_STOP_INVALID_CANARY' ? self::FAILURE : self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error('ERP-FIX-V1-I11-P03 SAFE STOP: '.$error->getMessage());
            return self::FAILURE;
        }
    }
}
