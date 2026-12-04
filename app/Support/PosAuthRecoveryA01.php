<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Diagnostics never include credentials, token values, payloads or exception messages. */
final class PosAuthRecoveryA01
{
    public function __construct(private readonly Request $request, private readonly string $operation) {}

    public function stage(string $stage, callable $work): mixed
    {
        $start = hrtime(true);
        try {
            $result = $work();
        } catch (\Throwable $e) {
            $this->write($stage, $start, 'FAILED', get_class($e));
            throw $e;
        }
        $this->write($stage, $start, 'OK');
        return $result;
    }

    private function write(string $stage, int $start, string $state, ?string $errorClass = null): void
    {
        self::log($this->request, [
            'operation' => $this->operation, 'stage' => $stage, 'state' => $state,
            'duration_ms' => (int) round((hrtime(true) - $start) / 1000000),
            'exception_class' => $errorClass,
        ]);
    }

    public static function rejected(Request $request): void
    {
        self::log($request, [
            'operation' => 'sync_auth', 'state' => 'REJECTED',
            'bearer_reason' => $request->attributes->get('pos_bearer_auth_reason_a01', 'UNKNOWN'),
            'device_reason' => $request->attributes->get('pos_device_auth_reason_a01', 'UNKNOWN'),
        ]);
    }

    private static function log(Request $request, array $data): void
    {
        // A logging outage must not break authentication or rollback credentials.
        try {
            $rid = (string) $request->attributes->get('request_id', '');
            if (!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $rid)) $rid = 'UNAVAILABLE';
            Log::channel('api')->info('POS_AUTH_A01', $data + ['request_id' => $rid]);
        } catch (\Throwable) {
            // Authentication result remains authoritative.
        }
    }
}
