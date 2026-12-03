<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Backoffice\V17NavigationContextResolver;
use Illuminate\Http\Request;

final class V17ReportRequestController extends Controller
{
    public function __construct(private readonly V17NavigationContextResolver $resolver)
    {
    }

    /**
     * One-use authorization read before opening an existing report route.
     * The destination's original route and API policies remain authoritative.
     */
    public function show(Request $request, string $chamberCode, string $itemCode)
    {
        $user = $request->user();
        if (! $user || ! (bool) $user->is_active) {
            return ApiResponse::error('Akun tidak aktif.', 'ACCOUNT_INACTIVE', 403);
        }
        $tokenName = strtolower((string) ($user->currentAccessToken()?->name ?? ''));
        if ($tokenName === 'pos' || str_starts_with($tokenName, 'pos:')) {
            return ApiResponse::error('Endpoint khusus sesi Backoffice.', 'BACKOFFICE_SESSION_REQUIRED', 403);
        }
        $context = $this->resolver->resolve($user);
        $tkj = collect($context['company_groups'])->first(fn ($group) => $group['code'] === 'tkj');
        if (!($tkj['can_select'] ?? false)) {
            return ApiResponse::error('Akses PT TKJ tidak tersedia.', 'PT_ACCESS_DENIED', 403);
        }
        $chamber = collect($context['chambers'])->first(fn ($row) => $row['code'] === $chamberCode);
        if (!$chamber || empty($chamber['can_view']) || empty($chamber['report_request']['can_view'])) {
            return ApiResponse::error('Akses Report & Request Chamber ditolak.', 'CHAMBER_REPORT_DENIED', 403);
        }
        $item = collect($chamber['report_request']['items'] ?? [])->first(fn ($row) => $row['code'] === $itemCode);
        if (!$item || empty($item['can_view']) || empty($item['path'])) {
            return ApiResponse::error('Item laporan tidak diizinkan Access Matrix.', 'REPORT_ITEM_DENIED', 403);
        }
        return ApiResponse::ok([
            'chamber_code' => $chamberCode,
            'item_code' => $itemCode,
            'path' => $item['path'],
        ]);
    }
}
