<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\PurchasingV2\ErpRaV1I03FinanceChamberCountService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

final class ErpRaV1I03FinanceChamberCountController extends Controller
{
    public function __invoke(Request $request, ErpRaV1I03FinanceChamberCountService $service)
    {
        $input = $request->validate(['company_code' => 'nullable|in:BKJB,MDMF,APB']);
        $actor = $request->user();
        if (!$actor || !$actor->is_active) throw new AuthorizationException('Akun tidak aktif.');
        $tokenName = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($tokenName === 'pos' || str_starts_with($tokenName, 'pos:')) {
            throw new AuthorizationException('Sesi POS tidak berhak mengakses Finance Chamber.');
        }
        return ApiResponse::ok($service->summary($actor, $input['company_code'] ?? null));
    }
}
