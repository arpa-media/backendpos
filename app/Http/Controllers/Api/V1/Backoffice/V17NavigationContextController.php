<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Backoffice\V17NavigationContextResolver;
use Illuminate\Http\Request;

final class V17NavigationContextController extends Controller
{
    public function __construct(private readonly V17NavigationContextResolver $resolver)
    {
    }

    public function index(Request $request)
    {
        if (! (bool) $request->user()?->is_active) {
            return ApiResponse::error('Akun tidak aktif.', 'ACCOUNT_INACTIVE', 403);
        }
        if ($this->isPosToken($request)) {
            return ApiResponse::error('Endpoint khusus sesi Backoffice.', 'BACKOFFICE_SESSION_REQUIRED', 403);
        }

        return ApiResponse::ok($this->resolver->resolve($request->user()));
    }

    public function group(Request $request, string $groupCode)
    {
        if (! (bool) $request->user()?->is_active) {
            return ApiResponse::error('Akun tidak aktif.', 'ACCOUNT_INACTIVE', 403);
        }
        if ($this->isPosToken($request)) {
            return ApiResponse::error('Endpoint khusus sesi Backoffice.', 'BACKOFFICE_SESSION_REQUIRED', 403);
        }

        $context = $this->resolver->resolve($request->user());
        $group = collect($context['company_groups'])->first(
            fn (array $entry) => $entry['code'] === strtolower($groupCode)
        );
        if (! $group || ! $group['can_select']) {
            return ApiResponse::error('Tidak memiliki assignment PT untuk portal ini.', 'PT_ACCESS_DENIED', 403);
        }

        // Company selection is not a grant to any of the existing business APIs.
        // Routes for each destination keep their existing Spatie/Access Matrix policy.
        return ApiResponse::ok([
            'group' => $group,
            'chambers' => strtolower($groupCode) === 'tkj' ? $context['chambers'] : [],
            'warehouse_portals' => strtolower($groupCode) === 'warehouse' ? $context['warehouse_portals'] : [],
            'contract_version' => $context['contract_version'],
        ]);
    }

    private function isPosToken(Request $request): bool
    {
        $name = strtolower((string) ($request->user()?->currentAccessToken()?->name ?? ''));
        return $name === 'pos' || str_starts_with($name, 'pos:');
    }
}
