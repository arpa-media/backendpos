<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\ErpPdFlowV2I11Hf02EvidenceService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

final class ErpPdFlowV2I11Hf02EvidenceController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I11Hf02EvidenceService $service) {}

    public function index(Request $request, string $role, string $requestId)
    {
        return $this->safe(fn() => ApiResponse::ok($this->service->listing($this->actor($request), $requestId, $role))
            ->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff'));
    }

    public function content(Request $request, string $role, string $requestId, string $fileId)
    {
        return $this->safe(function () use ($request, $role, $requestId, $fileId) {
            $result = $this->service->content($this->actor($request), $requestId, $role, $fileId);
            return response($result['bytes'], 200, [
                'Content-Type' => $result['mime'],
                'Content-Disposition' => 'inline; filename="'.$result['filename'].'"',
                'Content-Length' => (string) strlen($result['bytes']),
                'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY',
                'Cache-Control' => 'private, no-store',
            ]);
        });
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        if (!$actor || !(bool) $actor->is_active) throw new AuthorizationException('Akun Backoffice tidak aktif.');
        $token = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) {
            throw new AuthorizationException('Token Android POS tidak berhak membuka dokumen final.');
        }
        return $actor;
    }

    private function safe(callable $callback)
    {
        try { return $callback(); }
        catch (DomainException $error) {
            return ApiResponse::error($error->getMessage(), 'PUR_V2_VALIDATION', 422);
        }
    }
}
