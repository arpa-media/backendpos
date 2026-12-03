<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\I12I13UnifiedCompanyMappingService;
use Illuminate\Http\{JsonResponse, Request};

final class ErpRaV1I12I13CompanyMappingController extends Controller
{
    public function __construct(private readonly I12I13UnifiedCompanyMappingService $service) {}

    public function catalog(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'category_code' => ['nullable', 'regex:/^[A-Z0-9_]{2,40}$/D'],
            'treasury_account_id' => ['nullable', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
        ]);
        return response()->json(['data' => $this->service->catalog($request,
            $data['company_code'], $data['category_code'] ?? 'PURCHASE',
            $data['treasury_account_id'] ?? '')]);
    }

    public function save(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'category_code' => ['required', 'regex:/^[A-Z0-9_]{2,40}$/D'],
            'role' => 'required|in:AP_PO,PO_COST_OR_ASSET,BANK_CASH',
            'treasury_account_id' => ['nullable', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'company_coa_id' => ['required', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'expected_revision' => 'required|integer|min:0|max:100000',
        ]);
        return response()->json(['data' => $this->service->save($request, $data)]);
    }

    public function rename(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'expected_name' => 'required|string|max:180',
            'name' => 'required|string|min:3|max:180',
        ]);
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id) !== 1) {
            abort(422, 'Akun tidak valid.');
        }
        return response()->json(['data' => $this->service->renameCoa($request,
            $data['company_code'], $id, $data['expected_name'], $data['name'])]);
    }
}
