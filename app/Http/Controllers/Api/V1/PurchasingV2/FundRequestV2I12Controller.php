<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2SurplusService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class FundRequestV2I12Controller extends Controller
{
    public function __construct(private readonly FundRequestV2SurplusService $service) {}

    public function reviewerQueue(Request $request)
    {
        $input=$request->validate(['company_code'=>'nullable|in:BKJB,MDMF,APB']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->queue($this->actor($request),'reviewer',$input['company_code']??null)));
    }
    public function approverQueue(Request $request)
    {
        $input=$request->validate(['company_code'=>'nullable|in:BKJB,MDMF,APB']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->queue($this->actor($request),'approver',$input['company_code']??null)));
    }
    public function show(Request $request,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($request),$requestId)));
    }
    public function propose(Request $request,string $requestId)
    {
        $input=$request->validate([
            'expected_version'=>'required|integer|min:0','idempotency_key'=>'required|string|min:8|max:100',
            'receiving_treasury_account_id'=>'required|string|size:26',
            'reviewer_note'=>'nullable|string|max:2000',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->propose($this->actor($request),$requestId,$input),
            'Rekening pengembalian diajukan ke Finance Approver.'));
    }
    public function decide(Request $request,string $requestId)
    {
        $input=$request->validate([
            'expected_version'=>'required|integer|min:0','idempotency_key'=>'required|string|min:8|max:100',
            'decision'=>'required|in:APPROVE,REJECT','reason'=>'nullable|string|max:2000',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->decide($this->actor($request),$requestId,$input),
            'Keputusan pengembalian telah dicatat.'));
    }
    public function upload(Request $request,string $requestId)
    {
        $input=$request->validate([
            'expected_version'=>'required|integer|min:0','idempotency_key'=>'required|string|min:8|max:100',
            'amount'=>'required|string|regex:/^\d{1,18}(?:\.\d{1,2})?$/',
            'transferred_on'=>'required|date_format:Y-m-d',
            'bank_transfer_reference'=>'required|string|min:4|max:120',
            'note'=>'nullable|string|max:1000',
            'proof'=>'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->upload($this->actor($request),$requestId,$input,$request->file('proof')),
            'Bukti pengembalian diterima untuk verifikasi Finance. Belum otomatis dianggap uang masuk.'));
    }
    public function reviewProof(Request $request,string $requestId)
    {
        $input=$request->validate([
            'expected_version'=>'required|integer|min:0','idempotency_key'=>'required|string|min:8|max:100',
            'decision'=>'required|in:VERIFY,CORRECT','reason'=>'nullable|string|max:2000',
            'verified_amount'=>'required_if:decision,VERIFY|nullable|string|regex:/^\d{1,18}(?:\.\d{1,2})?$/',
            'received_on'=>'required_if:decision,VERIFY|nullable|date_format:Y-m-d',
            'bank_statement_reference'=>'required_if:decision,VERIFY|nullable|string|min:4|max:120',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->reviewProof($this->actor($request),$requestId,$input),
            'Keputusan verifikasi atau koreksi bukti telah dicatat.'));
    }
    public function proof(Request $request,string $requestId,string $proofId)
    {
        return $this->safe(function() use ($request,$requestId,$proofId) {
            $row=$this->service->privateProof($this->actor($request),$requestId,$proofId);
            return $this->download((string)$row->storage_path,(string)$row->original_name,(string)$row->mime_type);
        });
    }
    public function realizationDocument(Request $request,string $requestId,string $documentId)
    {
        return $this->safe(function() use ($request,$requestId,$documentId) {
            $row=$this->service->privateRealizationDocument($this->actor($request),$requestId,$documentId);
            return $this->download((string)$row->storage_path,(string)$row->original_name,(string)$row->mime_type);
        });
    }
    private function download(string $path,string $name,string $mime)
    {
        $filename=preg_replace('/[\r\n\x00-\x1F\x7F]+/u','_',$name);
        return Storage::disk('local')->download($path,$filename,[
            'Content-Type'=>$mime,'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff',
        ]);
    }
    private function actor(Request $request): User
    {
        $actor=$request->user();
        if (!$actor || !(bool)$actor->is_active) throw new AuthorizationException('Akun tidak aktif.');
        $token=strtolower((string)($actor->currentAccessToken()?->name??''));
        if ($token==='pos'||str_starts_with($token,'pos:')) throw new AuthorizationException('Akses hanya melalui Backoffice.');
        return $actor;
    }
    private function safe(callable $callback)
    {
        try { return $callback(); }
        catch (DomainException $e) {
            $message=$e->getMessage();
            $conflict=str_contains($message,'Versi')||str_contains($message,'Idempotency')
                ||str_contains($message,'sudah')||str_contains($message,'masih berjalan')
                ||str_contains($message,'diklaim');
            return ApiResponse::error($message,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
