<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpPdFixV1\ErpPdFlowV2I12Hf04Hf02CoaOptionsService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class ErpPdFlowV2I12Hf04Hf02CoaOptionsController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I12Hf04Hf02CoaOptionsService $service) {}

    public function index(Request $request)
    {
        $data=$request->validate([
            'company_code'=>['required','in:BKJB,MDMF'],
            'request_id'=>['required','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'role'=>['required','in:AP_PO,PO_COST_OR_ASSET,BANK_CASH'],
            'side'=>['required','in:V11,LEGACY'],
            'search'=>['nullable','string','max:80'],
            'account_type'=>['nullable','in:LIABILITY,ASSET,EXPENSE,OTHER_EXPENSE'],
        ]);
        try {
            return ApiResponse::ok($this->service->list($request,$data['company_code'],$data['request_id'],
                $data['role'],$data['side'],(string)($data['search']??''),$data['account_type']??null));
        }catch(InvalidArgumentException $e){return ApiResponse::error($e->getMessage(),'ERP_PD_I12_HF04_HF02_OPTIONS',422);}
    }
}
