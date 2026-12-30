<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\FixPos3I01SquadLookupAccess;
use App\Support\FixPos3I01SquadLookupContract as Contract;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Applied to GET /api/v1/pos/squad-users alone, inside the existing Sanctum group. */
final class FixPos3I01SquadLookupMatrix
{
    public function __construct(private readonly FixPos3I01SquadLookupAccess $access)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user instanceof User) {
            return $this->failure('Autentikasi diperlukan.', 'AUTH_REQUIRED', 401);
        }

        try {
            $status = $this->access->status($user);
        } catch (Throwable $error) {
            Log::warning('FIX-POS-3 I01 lookup access unavailable', Contract::failureMeta($error));
            return $this->failure('Akses Discount Squad belum dapat diperiksa.', 'SQUAD_ACCESS_UNAVAILABLE', 503);
        }
        if ($status !== 'ALLOWED') {
            // Do not let stale direct/inherited Spatie grants override Matrix deny.
            // The existing Matrix save flow reconciles Spatie; a read never writes.
            return $this->failure('Akses Discount Squad tidak diizinkan oleh Access Matrix.', $status, 403);
        }

        return $next($request);
    }

    private function failure(string $message, string $code, int $status): Response
    {
        return ApiResponse::error($message, $code, $status)->withHeaders([
            'Cache-Control' => Contract::CACHE,
            'X-POS-Squad-Lookup-Status' => $code,
        ]);
    }
}
