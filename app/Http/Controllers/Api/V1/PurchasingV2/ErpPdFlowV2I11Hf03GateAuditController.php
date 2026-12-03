<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\ErpPdFlowV2I11Hf03GateAuditService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

final class ErpPdFlowV2I11Hf03GateAuditController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I11Hf03GateAuditService $audit) {}

    public function show(Request $request, string $role, string $requestId)
    {
        try {
            $actor = $request->user();
            if (!$actor instanceof User || !(bool) $actor->is_active) {
                throw new AuthorizationException('Akun Backoffice tidak aktif.');
            }
            $token = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
            if ($token === 'pos' || str_starts_with($token, 'pos:')) {
                throw new AuthorizationException('Sesi Android POS tidak diizinkan.');
            }
            return ApiResponse::ok($this->audit->http($actor, $requestId, $role))
                ->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
        } catch (DomainException $error) {
            return ApiResponse::error($error->getMessage(), 'I11_HF03_PREREQUISITE', 422);
        }
    }
}
