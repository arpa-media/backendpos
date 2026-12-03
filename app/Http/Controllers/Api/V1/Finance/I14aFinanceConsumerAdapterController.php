<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\I14aFinanceConsumerAdapterService;
use Illuminate\Http\{JsonResponse, Request};

final class I14aFinanceConsumerAdapterController extends Controller
{
    public function __construct(private readonly I14aFinanceConsumerAdapterService $service) {}

    public function inspect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'process_code' => ['required', 'regex:/^[A-Z0-9_]{2,40}$/D'],
            'category_code' => ['nullable', 'regex:/^[A-Z0-9_]{2,40}$/D'],
            'treasury_account_id' => ['nullable', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'outlet_id' => ['nullable', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'payment_method_id' => ['nullable', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
        ]);
        return response()->json(['data' => $this->service->inspect($request, $data)]);
    }
}
