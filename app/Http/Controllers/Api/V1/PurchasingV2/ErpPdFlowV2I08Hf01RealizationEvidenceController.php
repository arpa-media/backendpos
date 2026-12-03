<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\ErpPdFlowV2I08Hf01RealizationEvidenceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

final class ErpPdFlowV2I08Hf01RealizationEvidenceController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I08Hf01RealizationEvidenceService $evidence) {}

    public function index(Request $request, string $requestId)
    {
        $scope = $this->scope($request);
        return ApiResponse::ok($this->evidence->listing($this->actor($request), $requestId, $scope))
            ->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }

    public function content(Request $request, string $requestId, string $documentId)
    {
        $scope = $this->scope($request);
        $result = $this->evidence->content($this->actor($request), $requestId, $documentId, $scope);
        return response($result['bytes'], 200, [
            'Content-Type' => $result['mime'],
            'Content-Disposition' => 'inline; filename="'.$result['filename'].'"',
            'Content-Length' => (string) strlen($result['bytes']),
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function scope(Request $request): string
    {
        $input = $request->validate(['scope' => 'required|in:MINE,REVIEW,FINANCE_REVIEWER']);
        return (string) $input['scope'];
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        if (! $actor || ! (bool) $actor->is_active) {
            throw new AuthorizationException('Akun Backoffice tidak aktif.');
        }
        $token = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) {
            throw new AuthorizationException('Token Android POS tidak boleh mengakses bukti realisasi.');
        }
        return $actor;
    }
}
