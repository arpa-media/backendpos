<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\I11Hf04TreasuryIdentityService;
use Illuminate\Http\{JsonResponse, Request};

final class ErpRaV1I11Hf04TreasuryController extends Controller
{
    public function __construct(private readonly I11Hf04TreasuryIdentityService $service) {}

    public function preview(Request $request): JsonResponse
    {
        $input = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'request_id' => ['required', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
        ]);
        return response()->json(['success' => true,
            'data' => $this->service->preview($request, $input['company_code'], $input['request_id'])]);
    }

    public function update(Request $request): JsonResponse
    {
        $input = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'request_id' => ['required', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'bank_name' => 'required|string|min:2|max:120',
            'account_number' => ['required', 'string', 'regex:/^[0-9]{6,30}$/D'],
            'account_name' => 'nullable|string|max:160',
            'expected_fingerprint' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'evidence_reference' => 'required|string|min:6|max:160',
            'reason' => 'required|string|min:10|max:1000',
            'bank_identity_attested' => 'required|accepted',
        ]);
        return response()->json(['success' => true, 'data' => $this->service->update(
            $request, $input['company_code'], $input['request_id'], $input)]);
    }
}
