<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\PurchasingV2\ErpV8I03Hf02QueueParityService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/** Read-only, Sanctum-protected transport comparison for own approval scope. */
final class ErpV8I03Hf02QueueParityController extends Controller
{
    public function __invoke(Request $request, ErpV8I03Hf02QueueParityService $probe)
    {
        $actor = $request->user();
        if (!$actor || !(bool) $actor->is_active) {
            throw new AuthorizationException('Akun Backoffice tidak aktif.');
        }
        $tokenName = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($tokenName === 'pos' || str_starts_with($tokenName, 'pos:')) {
            throw new AuthorizationException('Endpoint hanya untuk Backoffice.');
        }
        $filters = $request->validate([
            'company_code' => 'nullable|string|max:32',
            'chamber_code' => 'nullable|string|max:40',
            'mode' => 'nullable|in:PENGAJUAN,REIMBURSE,ALL',
        ]);
        return ApiResponse::ok($probe->report($actor,
            $filters['company_code'] ?? null,
            $filters['chamber_code'] ?? null,
            $filters['mode'] ?? 'PENGAJUAN'), 'ERP V8 I03 HF02 diagnostic only');
    }
}
