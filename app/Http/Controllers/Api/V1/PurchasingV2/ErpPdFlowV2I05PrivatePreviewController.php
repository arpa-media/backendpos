<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\ErpPdFlowV2I05PrivatePreviewService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/** A private binary response (same Sanctum token), not a public storage URL. */
final class ErpPdFlowV2I05PrivatePreviewController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I05PrivatePreviewService $preview) {}

    public function transferInfo(Request $request, string $requestId)
    {
        return ApiResponse::ok($this->preview->metadata($this->actor($request), $requestId))
            ->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }

    public function transferContent(Request $request, string $requestId)
    {
        $content = $this->preview->content($this->actor($request), $requestId);
        return response($content['bytes'], 200, [
            'Content-Type' => $content['mime'],
            'Content-Disposition' => 'inline; filename="'.$content['filename'].'"',
            'Content-Length' => (string)strlen($content['bytes']),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'X-Frame-Options' => 'DENY', // Browser previews use a same-session blob URL.
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        if (!$actor || !(bool)$actor->is_active) throw new AuthorizationException('Akun Backoffice tidak aktif.');
        $token = strtolower((string)($actor->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) throw new AuthorizationException('Token Android POS tidak diizinkan.');
        return $actor;
    }
}
