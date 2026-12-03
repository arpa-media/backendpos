<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\PurchasingV2\FundRequestV2LauncherContextService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

final class FundRequestV2LauncherController extends Controller
{
    public function __construct(private readonly FundRequestV2LauncherContextService $context) {}

    public function show(Request $request, string $chamberSlug)
    {
        $user = $request->user();
        if (!$user || !(bool) $user->is_active) {
            throw new AuthorizationException('Akun Backoffice tidak aktif.');
        }
        $tokenName = strtolower((string) ($user->currentAccessToken()?->name ?? ''));
        if ($tokenName === 'pos' || str_starts_with($tokenName, 'pos:')) {
            throw new AuthorizationException('Endpoint hanya untuk sesi Backoffice.');
        }
        if (!preg_match('/^[a-z-]{2,40}$/D', $chamberSlug)) {
            throw new AuthorizationException('Chamber tidak valid.');
        }
        return ApiResponse::ok($this->context->resolve($user, $chamberSlug));
    }
}
