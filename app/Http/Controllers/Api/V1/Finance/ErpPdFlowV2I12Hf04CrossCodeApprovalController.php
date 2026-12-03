<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpPdFixV1\ErpPdFlowV2I12Hf04CrossCodeApprovalService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class ErpPdFlowV2I12Hf04CrossCodeApprovalController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I12Hf04CrossCodeApprovalService $service) {}

    public function index(Request $request)
    {
        $data=$request->validate([
            'company_code'=>['required','in:BKJB,MDMF'],
            'request_id'=>['required','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
        ]);
        try {return ApiResponse::ok($this->service->listing($request,$data['company_code'],$data['request_id']));}
        catch(InvalidArgumentException $e){return ApiResponse::error($e->getMessage(),'ERP_PD_I12_HF04_REVIEW',422);}
    }

    public function propose(Request $request)
    {
        $data=$request->validate([
            'company_code'=>['required','in:BKJB,MDMF'],
            'request_id'=>['required','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'role'=>['required','in:AP_PO,PO_COST_OR_ASSET,BANK_CASH'],
            'v11_coa_id'=>['required','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'legacy_coa_id'=>['required','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'reason'=>['required','string','min:20','max:1200'],
            'evidence_reference'=>['required','string','min:6','max:160'],
            'bank_identity_attested'=>['required','boolean'],
        ]);
        try {return ApiResponse::ok($this->service->propose($request,$data));}
        catch(InvalidArgumentException $e){return ApiResponse::error($e->getMessage(),'ERP_PD_I12_HF04_PROPOSAL',422);}
    }

    public function decide(Request $request)
    {
        $data=$request->validate([
            'company_code'=>['required','in:BKJB,MDMF'],
            'request_id'=>['required','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'review_id'=>['required','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'],
            'decision'=>['required','in:APPROVE,REJECT'],
            'decision_note'=>['required','string','min:20','max:1200'],
        ]);
        try {return ApiResponse::ok($this->service->decide($request,$data));}
        catch(InvalidArgumentException $e){return ApiResponse::error($e->getMessage(),'ERP_PD_I12_HF04_DECISION',422);}
    }
}
