<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Security\ErpFixV1I11P03MatrixDecision;
use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Symfony\Component\HttpFoundation\Response;

final class ErpFixV1I11P03Permission
{
    public function handle(Request $request, Closure $next, string $permission, ?string $guard = null): Response
    {
        $decision = app(ErpFixV1I11P03MatrixDecision::class);
        if (! $decision->shouldEnforce($request)) {
            return app(PermissionMiddleware::class)->handle($request, $next, $permission, $guard);
        }
        if ($guard !== null && $guard !== 'web') {
            throw new \RuntimeException('I11-P03 SAFE STOP: non-web route permission guard');
        }
        return $decision->enforce($request, $next, [$permission]);
    }
}
