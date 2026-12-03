<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\ErpPdFlowV2I11Hf05RecoveryService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

final class ErpPdFlowV2I11Hf05RecoveryController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I11Hf05RecoveryService $recovery) {}

    public function preview(Request $request, string $requestId)
    {
        try {
            return ApiResponse::ok($this->recovery->preview($this->actor($request), $requestId))
                ->header('Cache-Control', 'private, no-store')
                ->header('X-Content-Type-Options', 'nosniff');
        } catch (DomainException $error) {
            return ApiResponse::error($error->getMessage(), 'I11_HF05_RECOVERY_NOT_READY', 422);
        }
    }

    public function attest(Request $request, string $requestId)
    {
        try {
            $payload = $request->validate([
                'expected_version' => ['required', 'integer', 'min:0'],
                'idempotency_key' => ['required', 'string', 'min:16', 'max:100'],
                'acknowledgment' => ['required', 'string'],
                'reviewer_note' => ['required', 'string', 'min:20', 'max:2000'],
                'discount_amount' => ['nullable', 'string', 'max:35'],
                'deduction_amount' => ['nullable', 'string', 'max:35'],
                'confirmed_checks' => ['required', 'array', 'size:3'],
                'confirmed_checks.*' => ['required', 'string', 'max:32'],
                'lines' => ['required', 'array', 'min:1', 'max:200'],
                'lines.*.request_item_id' => ['required', 'string', 'size:26'],
                'lines.*.actual_qty' => ['required', 'string', 'max:35'],
                'lines.*.adjusted_amount' => ['required', 'string', 'max:35'],
                'lines.*.note' => ['nullable', 'string', 'max:500'],
            ]);
            return ApiResponse::ok($this->recovery->attest($this->actor($request), $requestId, $payload))
                ->header('Cache-Control', 'private, no-store')
                ->header('X-Content-Type-Options', 'nosniff');
        } catch (DomainException $error) {
            return ApiResponse::error($error->getMessage(), 'I11_HF05_RECOVERY_REJECTED', 422);
        }
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        if (!$actor instanceof User || !(bool) $actor->is_active) {
            throw new AuthorizationException('Akun Backoffice tidak aktif.');
        }
        $token = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) {
            throw new AuthorizationException('Sesi Android POS tidak diizinkan untuk recovery Finance.');
        }
        return $actor;
    }
}
