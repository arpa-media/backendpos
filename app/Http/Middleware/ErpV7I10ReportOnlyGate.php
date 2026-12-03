<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Auth\ErpV7I10ReportOnlyPolicy as Policy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Applied to the API middleware group to cover ALL API route files, not only routes/api.php. */
final class ErpV7I10ReportOnlyGate
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = trim($request->path(), '/');
        if ($path === 'api/v1/auth/login') return $next($request);
        // Sanctum must be resolved explicitly: API group middleware precedes route-level auth:sanctum.
        // Anonymous requests continue to their existing guards; no new authentication grant.
        $user = $request->user('sanctum');
        if (!$user) return $next($request);

        $user->loadMissing(['roles','accessAssignment.role']);
        $spatie = $user->roles->pluck('name')->all();
        $code = $user->accessAssignment?->role?->code;
        $profile = Policy::classify($spatie, is_string($code) ? $code : null);
        if ($profile === null) return $next($request);

        if (!Policy::allows($profile, $request->method(), $path)) {
            return response()->json([
                'message' => 'Akun ini hanya memiliki akses ke portal report yang ditetapkan.',
                'error_code' => 'ERP_V7_I10_REPORT_ONLY_FORBIDDEN',
            ], 403);
        }

        return $next($request);
    }
}
