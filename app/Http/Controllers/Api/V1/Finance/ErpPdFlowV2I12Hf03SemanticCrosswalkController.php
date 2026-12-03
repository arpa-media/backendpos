<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpPdFixV1\ErpPdFlowV2I12Hf03SemanticCrosswalkService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class ErpPdFlowV2I12Hf03SemanticCrosswalkController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I12Hf03SemanticCrosswalkService $service) {}

    public function index(Request $request)
    {
        $input=$request->validate([
            'company_code'=>['required','in:BKJB,MDMF'],
            'request_id'=>['required','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'role'=>['nullable','in:ALL,AP_PO,PO_COST_OR_ASSET,BANK_CASH'],
            'limit'=>['nullable','integer','min:1','max:30'],
            'search'=>['nullable','string','max:50'],
        ]);
        try {
            return ApiResponse::ok($this->service->http($request,$input['company_code'],
                $input['request_id'],(string)($input['role']??'ALL'),(int)($input['limit']??12),
                (string)($input['search']??'')));
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(),'ERP_PD_I12_HF03_REVIEW',422);
        }
    }
}
