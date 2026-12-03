<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\ErpPdFlowV2I12SettlementService;
use App\Support\PurchasingV2\FundRequestV2I12ReceiptPdf;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

final class ErpPdFlowV2I12SettlementController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I12SettlementService $service) {}

    public function show(Request $request,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($request),$requestId)));
    }

    public function receipt(Request $request,string $requestId,FundRequestV2I12ReceiptPdf $pdf)
    {
        return $this->safe(function()use($request,$requestId,$pdf){
            $document=$this->service->receiptDocument($this->actor($request),$requestId);
            $filename=(string)$document['number'].'-'.($document['type']==='SERVICE_ACCEPTANCE'?'SA':'GR').'.pdf';
            return response($pdf->render($document),200,[
                'Content-Type'=>'application/pdf',
                'Content-Disposition'=>'inline; filename="'.$filename.'"',
                'X-Content-Type-Options'=>'nosniff',
                'Cache-Control'=>'private, no-store',
            ]);
        });
    }

    public function complete(Request $request,string $requestId)
    {
        $input=$request->validate([...$this->mutationRules(),
            'accepted'=>'required|accepted','completed_on'=>'required|date_format:Y-m-d',
            'evidence_document_id'=>'required|string|size:26',
            'completion_note'=>'required|string|min:10|max:2000']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->complete($this->actor($request),$requestId,$input),
            'GR/SA COMPLETE. Selisih tervalidasi; posting intent menunggu keputusan kebijakan akuntansi.'));
    }

    public function stageGpDrafts(Request $request,string $requestId)
    {
        $input=$request->validate([...$this->mutationRules(),
            'advance_coa_id'=>'required|string|max:30',
            'expense_coa_id'=>'required|string|max:30','vat_coa_id'=>'nullable|string|max:30']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->stageGpDrafts($this->actor($request),$requestId,$input),
            'Draft General Posting disiapkan. Tidak ada posting GL otomatis.'));
    }

    private function mutationRules():array
    {
        return ['expected_version'=>'required|integer|min:0',
            'idempotency_key'=>'required|string|min:8|max:100|regex:/^[a-zA-Z0-9:_.-]+$/'];
    }

    private function actor(Request $request):User
    {
        $actor=$request->user();
        if(!$actor||(bool)$actor->is_active!==true)throw new AuthorizationException('Akun tidak aktif.');
        $token=strtolower((string)($actor->currentAccessToken()?->name??''));
        if($token==='pos'||str_starts_with($token,'pos:'))throw new AuthorizationException('Sesi POS tidak berhak.');
        return $actor;
    }

    private function safe(callable $operation)
    {
        try{return $operation();}catch(DomainException $e){
            $msg=$e->getMessage();
            $conflict=str_contains($msg,'Versi')||str_contains($msg,'Idempotency')
                ||str_contains($msg,'sudah')||str_contains($msg,'berubah');
            return ApiResponse::error($msg,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
