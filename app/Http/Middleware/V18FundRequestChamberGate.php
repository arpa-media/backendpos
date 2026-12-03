<?php

namespace App\Http\Middleware;

use App\Services\Purchasing\V18FundRequestChamberAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class V18FundRequestChamberGate
{
    public function __construct(private readonly V18FundRequestChamberAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() || ! $this->access->allowed($request->user())) {
            abort(403, 'Fund Request hanya untuk Chamber Operasional, Human Resource, Finance, General Affair, dan Brand dengan Access Matrix yang sesuai.');
        }
        return $next($request);
    }
}
