<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\I12I13R02UniversalTemplateService;
use Illuminate\Http\{JsonResponse, Request};

final class ErpRaV1I12I13R02UniversalTemplatesController extends Controller
{
    public function __construct(private readonly I12I13R02UniversalTemplateService $service) {}

    public function catalog(Request $request): JsonResponse
    {
        $input = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'process_code' => 'required|string|max:40',
            'category_code' => ['nullable', 'regex:/^[A-Z0-9_]{2,40}$/D'],
            'treasury_account_id' => ['nullable', 'string', 'size:26'],
            'outlet_id' => ['nullable', 'string', 'size:26'],
            'payment_method_id' => ['nullable', 'string', 'size:26'],
        ]);
        return response()->json(['data' => $this->service->catalog($request,
            $input['company_code'], $input['process_code'], $input['category_code'] ?? 'ALL',
            $input['treasury_account_id'] ?? '', $input['outlet_id'] ?? '',
            $input['payment_method_id'] ?? '')]);
    }

    public function save(Request $request): JsonResponse
    {
        $input = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'process_code' => 'required|string|max:40',
            'category_code' => ['required', 'regex:/^[A-Z0-9_]{2,40}$/D'],
            'role' => 'required|string|max:32',
            'treasury_account_id' => ['nullable', 'string', 'size:26'],
            'outlet_id' => ['nullable', 'string', 'size:26'],
            'payment_method_id' => ['nullable', 'string', 'size:26'],
            'company_coa_id' => ['required', 'string', 'size:26'],
            'expected_revision' => 'required|integer|min:0|max:100000',
        ]);
        return response()->json(['data' => $this->service->save($request, $input)]);
    }

    public function resolve(Request $request): JsonResponse
    {
        $input = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'process_code' => 'required|string|max:40',
            'category_code' => ['required', 'regex:/^[A-Z0-9_]{2,40}$/D'],
            'treasury_account_id' => ['nullable', 'string', 'size:26'],
            'outlet_id' => ['nullable', 'string', 'size:26'],
            'payment_method_id' => ['nullable', 'string', 'size:26'],
        ]);
        return response()->json(['data' => $this->service->resolveDefaults($request,
            $input['company_code'], $input['process_code'], $input['category_code'],
            $input['treasury_account_id'] ?? '', $input['outlet_id'] ?? '',
            $input['payment_method_id'] ?? '')]);
    }
}
