<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpPdFixV1\ErpPdFlowV2I07Hf04PolicyBService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class ErpPdFlowV2I07Hf04PolicyBController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I07Hf04PolicyBService $service) {}

    public function preview(Request $request)
    {
        $input = $request->validate([
            'company_code' => ['required','in:BKJB,MDMF,APB'],
            'request_id' => ['required','string','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
        ]);
        try {
            return ApiResponse::ok($this->service->preview($request, $input['company_code'], $input['request_id']));
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'ERP_PD_I07_HF04_GATE', 422);
        }
    }

    public function saveMap(Request $request)
    {
        $input = $request->validate([
            'company_code' => ['required','in:BKJB,MDMF,APB'],
            'request_id' => ['required','string','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'role' => ['required','in:AP_PO,PO_COST_OR_ASSET,BANK_CASH'],
            'v11_coa_id' => ['required','string','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'expected_revision' => ['required','integer','min:0'],
        ]);
        try {
            return ApiResponse::ok($this->service->saveMap($request, $input));
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'ERP_PD_I07_HF04_MAPPING', 422);
        }
    }
}
