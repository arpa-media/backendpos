<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\I14bControlledConsumerCoaService;
use Illuminate\Http\{JsonResponse, Request};

final class I14bControlledConsumerCutoverController extends Controller
{
    public function __construct(private readonly I14bControlledConsumerCoaService $service) {}

    private function validateScope(Request $request, bool $prepare): array
    {
        $rules = [
            'company_code' => 'required|in:BKJB,MDMF',
            'process_code' => 'required|in:PAYROLL,COGS',
            'category_code' => 'nullable|in:ALL',
            'outlet_id' => ['nullable', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'payment_method_id' => 'prohibited', 'treasury_account_id' => 'prohibited',
        ];
        if ($prepare) {
            $rules['evidence_reference'] = 'required|string|min:5|max:120';
            $rules['acceptance_verified'] = 'required|accepted';
        }
        return $request->validate($rules);
    }

    public function status(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->status($request, $this->validateScope($request, false))]);
    }

    public function prepare(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->prepare($request, $this->validateScope($request, true))]);
    }

    public function activate(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->activate($request, $this->validateScope($request, false))]);
    }

    public function disable(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->disable($request, $this->validateScope($request, false))]);
    }
}
