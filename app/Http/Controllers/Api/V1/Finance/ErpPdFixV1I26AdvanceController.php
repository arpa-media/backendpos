<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpPdFixV1\I26AdvanceHandoffService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

final class ErpPdFixV1I26AdvanceController extends Controller
{
    public function __construct(private readonly I26AdvanceHandoffService $service) {}

    private function safe(callable $handler)
    {
        try { return ApiResponse::ok($handler()); }
        catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(),'ERP_PD_I26_VALIDATION',422);
        }
    }

    public function queue(Request $request)
    {
        $v=$request->validate([
            'company_code'=>['required','in:BKJB,MDMF,APB'],
            'per_page'=>['nullable','integer','min:10','max:100'],
        ]);
        return $this->safe(fn()=>$this->service->queue($request,$v['company_code'],(int)($v['per_page']??50)));
    }

    public function detail(Request $request,string $id)
    {
        return $this->safe(fn()=>$this->service->detail($request,$id));
    }

    public function draft(Request $request,string $id)
    {
        // The signed I09 transfer itself is NEVER created by this endpoint.
        $v=$request->validate([
            'confirm_evidence'=>['required','accepted'],
            'legacy_journal_checked'=>['required','accepted'],
            'i24_live_audit_reviewed'=>['required','accepted'],
            'reason'=>['required','string','min:10','max:1000'],
        ]);
        return $this->safe(fn()=>$this->service->draft($request,$id,trim($v['reason'])));
    }

    public function proof(Request $request,string $id)
    {
        // Stream only an existing verified private I09 attachment, inline.
        try {
            $row=$this->service->proof($request,$id);
            $name=preg_replace('/[\r\n\x00-\x1F\x7F]+/u','_',basename((string)$row->proof_original_name));
            return Storage::disk('local')->response((string)$row->proof_storage_path,
                $name?:'Bukti-Transfer',[
                    'Content-Type'=>(string)$row->proof_mime_type,
                    'Cache-Control'=>'private, no-store, max-age=0',
                    'X-Content-Type-Options'=>'nosniff',
                    'Content-Security-Policy'=>"default-src 'none'; sandbox",
                ],'inline');
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(),'ERP_PD_I26_PROOF_VALIDATION',422);
        }
    }
}
