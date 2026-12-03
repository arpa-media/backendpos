<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * I09: deprecated V17 hierarchy ADMIN UI/API is permanently retired.
 * DO NOT put this middleware on navigation/company membership reads used by PT picker.
 * PRv2 approval is authorized by the ERP V7 per-chamber Access Matrix instead.
 */
final class ErpV7I09RetiredHierarchyEndpoint
{
    public function handle(Request $request, Closure $next): mixed
    {
        abort(410, 'Pengaturan hierarchy V17 telah dipensiunkan. Gunakan Access Matrix PRv2.');
    }
}
