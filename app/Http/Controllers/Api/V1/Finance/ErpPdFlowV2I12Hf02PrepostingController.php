<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpPdFixV1\ErpPdFlowV2I12Hf02PrepostingReconciliationService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class ErpPdFlowV2I12Hf02PrepostingController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I12Hf02PrepostingReconciliationService $service) {}

    public function preview(Request $request)
    {
        $input=$request->validate([
            'company_code'=>['required','in:BKJB,MDMF,APB'],
            'request_id'=>['required','string','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
        ]);
        try{
            return ApiResponse::ok($this->service->http($request,$input['company_code'],$input['request_id']));
        }catch(InvalidArgumentException $e){
            return ApiResponse::error($e->getMessage(),'ERP_PD_I12_HF02_REVIEW',422);
        }
    }
}
