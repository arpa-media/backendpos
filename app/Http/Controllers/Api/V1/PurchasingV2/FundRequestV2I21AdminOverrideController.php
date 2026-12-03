<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2ExecutiveAdminOverrideService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/** No duplicate approval path: only admin reversal before downstream processing. */
final class FundRequestV2I21AdminOverrideController extends Controller
{
    public function __construct(private readonly FundRequestV2ExecutiveAdminOverrideService $service) {}

    public function eligibility(Request $request, string $requestId)
    {
        return $this->safe(fn () => ApiResponse::ok($this->service->eligibility($this->actor($request), $requestId)));
    }

    public function reverse(Request $request, string $requestId)
    {
        $validated = $request->validate([
            'expected_version' => 'required|integer|min:0',
            'idempotency_key' => 'required|string|regex:/^[A-Za-z0-9:_.-]{8,100}$/',
            'reason' => 'required|string|min:10|max:2000',
        ]);
        return $this->safe(fn () => ApiResponse::ok($this->service->reverseApproval(
            $this->actor($request), $requestId, (int) $validated['expected_version'],
            (string) $validated['idempotency_key'], (string) $validated['reason']
        ), 'Persetujuan Executive berhasil di-override dan proses GA/Finance belum dimulai dibatalkan.'));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        if (!$actor || !(bool) $actor->is_active) throw new AuthorizationException('Akun Backoffice tidak aktif.');
        $name = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($name === 'pos' || str_starts_with($name, 'pos:')) {
            throw new AuthorizationException('Token Android POS tidak diizinkan.');
        }
        return $actor;
    }

    private function safe(callable $fn)
    {
        try { return $fn(); }
        catch (DomainException $e) {
            $message = $e->getMessage();
            $conflict = str_contains($message, 'Versi') || str_contains($message, 'Idempotency')
                || str_contains($message, 'sudah ditindaklanjuti') || str_contains($message, 'Override ditolak');
            return ApiResponse::error($message, $conflict ? 'PUR_V2_I21_CONFLICT' : 'PUR_V2_I21_VALIDATION',
                $conflict ? 409 : 422);
        }
    }
}
