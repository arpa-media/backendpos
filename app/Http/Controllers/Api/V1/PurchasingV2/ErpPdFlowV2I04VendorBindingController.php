<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\ErpPdFlowV2I04VendorBindingService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

final class ErpPdFlowV2I04VendorBindingController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I04VendorBindingService $binding) {}

    public function requesterShow(Request $request, string $slug, string $requestId)
    {
        return ApiResponse::ok($this->binding->requesterShow($this->actor($request), $slug, $requestId));
    }

    public function requesterSave(Request $request, string $slug, string $requestId)
    {
        $input = $request->validate([
            'expected_vendor_version' => 'required|integer|min:0',
            'idempotency_key' => 'required|string|min:12|max:120',
            'vendor_id' => 'sometimes|nullable|ulid',
            'name' => 'sometimes|nullable|string|max:180',
            'address' => 'sometimes|nullable|string|max:4000',
            'pic_name' => 'sometimes|nullable|string|max:120',
            'whatsapp' => 'sometimes|nullable|string|max:32',
            'email' => 'sometimes|nullable|email:rfc|max:190',
            'bank_name' => 'sometimes|nullable|string|max:120',
            'bank_account_holder' => 'sometimes|nullable|string|max:180',
            // These keys intentionally contain "pin" for global client-debug redaction.
            'vendor_bank_pin' => 'sometimes|nullable|string|max:64',
            'vendor_npwp_pin' => 'sometimes|nullable|string|max:32',
            'clear_bank_account' => 'sometimes|boolean',
            'clear_npwp' => 'sometimes|boolean',
        ]);
        return ApiResponse::ok($this->binding->requesterSave($this->actor($request), $slug, $requestId, $input),
            'Snapshot vendor pengajuan tersimpan.');
    }

    public function reviewerShow(Request $request, string $requestId)
    {
        return ApiResponse::ok($this->binding->reviewerShow($this->actor($request), $requestId));
    }

    public function reviewerVendors(Request $request, string $requestId)
    {
        $data = $request->validate(['search' => 'sometimes|nullable|string|max:120']);
        return ApiResponse::ok($this->binding->reviewerVendors($this->actor($request), $requestId,
            trim((string)($data['search'] ?? ''))));
    }

    public function reviewerResolve(Request $request, string $requestId)
    {
        $data = $request->validate([
            'mode' => 'required|in:SELECT_EXISTING,CREATE_FROM_PROPOSAL',
            'vendor_id' => 'required_if:mode,SELECT_EXISTING|nullable|ulid',
            'reviewer_verified' => 'sometimes|boolean',
            'expected_vendor_version' => 'required|integer|min:0',
            'idempotency_key' => 'required|string|min:12|max:120',
        ]);
        return ApiResponse::ok($this->binding->reviewerResolve($this->actor($request), $requestId, $data),
            'Finance Reviewer mengikat vendor master ke pengajuan.');
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        if (!$actor || !(bool)$actor->is_active) throw new AuthorizationException('Sesi Backoffice tidak aktif.');
        $token = strtolower((string)($actor->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) {
            throw new AuthorizationException('API vendor pengajuan hanya untuk Backoffice.');
        }
        return $actor;
    }
}
