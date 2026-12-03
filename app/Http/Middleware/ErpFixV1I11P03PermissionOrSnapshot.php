<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Security\ErpFixV1I11P03MatrixDecision;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ErpFixV1I11P03PermissionOrSnapshot
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $decision = app(ErpFixV1I11P03MatrixDecision::class);
        if (! $decision->shouldEnforce($request)) {
            return app(PermissionOrSnapshot::class)->handle($request, $next, ...$permissions);
        }
        return $decision->enforce($request, $next, $permissions);
    }
}
