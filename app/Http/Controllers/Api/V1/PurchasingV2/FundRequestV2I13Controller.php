<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2TaxService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class FundRequestV2I13Controller extends Controller
{
    public function __construct(private readonly FundRequestV2TaxService $service) {}

    public function queue(Request $request,string $role)
    {
        $input=$request->validate(['company_code'=>'nullable|in:BKJB,MDMF,APB']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->queue($this->actor($request),$role,$input['company_code']??null)));
    }
    public function show(Request $request,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($request),$requestId)));
    }
    public function review(Request $request,string $requestId)
    {
        $input=$request->validate([
            ...$this->commonRules(),
            'vendor_name'=>'required|string|min:2|max:255',
            'vendor_type'=>'required|in:PERSONAL,COMPANY',
            'vendor_reference'=>'nullable|string|max:120',
            'vendor_address'=>'nullable|string|max:2000',
            'vendor_npwp'=>'nullable|string|max:32',
            'vendor_nik'=>'nullable|string|max:16',
            'dpp'=>'required|string|regex:/^\d{1,18}(?:\.\d{1,2})?$/',
            'ppn_rate_bps'=>'required|integer|min:0|max:10000',
            'pph_rate_bps'=>'required|integer|min:0|max:10000',
            'required_documents'=>'present|array|max:6', // ERP_PD_FLOW_V2_I09_MAX_DOCS
            'required_documents.*'=>'required|in:NPWP,KTP,FAKTUR,FAKTUR_PAJAK,NOTA_KWITANSI,LAINNYA', // ERP_PD_FLOW_V2_I09_DOC_TYPES
            'reviewer_note'=>'nullable|string|max:2000',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->review($this->actor($request),$requestId,$input),
            'Review vendor dan pajak tersimpan. Dokumen diminta kepada requester bila diperlukan.'));
    }
    public function upload(Request $request,string $requestId)
    {
        $input=$request->validate([
            ...$this->commonRules(),
            'document_type'=>'required|in:NPWP,KTP,FAKTUR,FAKTUR_PAJAK,NOTA_KWITANSI,LAINNYA', // ERP_PD_FLOW_V2_I09_UPLOAD_TYPE
            'file'=>'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->upload($this->actor($request),$requestId,$input,$request->file('file')),
            'Lampiran tersimpan secara privat dan menunggu pemeriksaan Finance Reviewer.'));
    }
    public function check(Request $request,string $requestId,string $docId)
    {
        $input=$request->validate([...$this->commonRules(),
            'decision'=>'required|in:ACCEPT,CORRECT','reason'=>'nullable|string|max:2000']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->checkDocument($this->actor($request),$requestId,$docId,$input),
            'Keputusan pemeriksaan dokumen tersimpan.'));
    }
    public function submit(Request $request,string $requestId)
    {
        $input=$request->validate($this->commonRules());
        return $this->safe(fn()=>ApiResponse::ok($this->service->submit($this->actor($request),$requestId,$input),
            'Review pajak diteruskan ke Finance Approver.'));
    }
    public function decide(Request $request,string $requestId)
    {
        $input=$request->validate([...$this->commonRules(),
            'decision'=>'required|in:APPROVE,REJECT','reason'=>'nullable|string|max:2000']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->decide($this->actor($request),$requestId,$input),
            'Keputusan tercatat. Jika disetujui, GR/SA diterbitkan otomatis.'));
    }
    public function issueApprovedGr(Request $request,string $requestId)
    {
        $input=$request->validate($this->commonRules());
        return $this->safe(fn()=>ApiResponse::ok(
            $this->service->issuePreviouslyApproved($this->actor($request),$requestId,$input),
            'GR/SA diterbitkan dari persetujuan kajian pajak yang telah tercatat.'));
    }
    public function document(Request $request,string $requestId,string $docId)
    {
        return $this->safe(function() use($request,$requestId,$docId) {
            $doc=$this->service->privateDocument($this->actor($request),$requestId,$docId);
            $filename=preg_replace('/[\r\n\x00-\x1F\x7F]+/u','_',(string)$doc->original_name);
            return Storage::disk('local')->download((string)$doc->storage_path,$filename,[
                'Content-Type'=>(string)$doc->mime_type,'Cache-Control'=>'private, no-store',
                'X-Content-Type-Options'=>'nosniff',
            ]);
        });
    }
    private function commonRules():array
    {
        return ['expected_version'=>'required|integer|min:0',
            'idempotency_key'=>'required|string|min:8|max:100|regex:/^[a-zA-Z0-9:_.-]+$/'];
    }
    private function actor(Request $request):User
    {
        $actor=$request->user();
        if (!$actor||(bool)$actor->is_active!==true) throw new AuthorizationException('Akun tidak aktif.');
        $token=strtolower((string)($actor->currentAccessToken()?->name??''));
        if ($token==='pos'||str_starts_with($token,'pos:')) throw new AuthorizationException('Hanya Backoffice.');
        return $actor;
    }
    private function safe(callable $fn)
    {
        try{return $fn();}
        catch(DomainException $e) {
            $message=$e->getMessage();
            $conflict=str_contains($message,'Versi')||str_contains($message,'sudah')
                ||str_contains($message,'Idempotency')||str_contains($message,'menunggu');
            return ApiResponse::error($message,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
