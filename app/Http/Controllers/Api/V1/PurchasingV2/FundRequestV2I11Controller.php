<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2ShortfallService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class FundRequestV2I11Controller extends Controller
{
    public function __construct(private readonly FundRequestV2ShortfallService $service) {}

    public function reviewerQueue(Request $request)
    {
        $filter=$request->validate(['company_code'=>'nullable|in:BKJB,MDMF,APB']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->queue($this->actor($request),'reviewer',$filter['company_code']??null)));
    }
    public function approverQueue(Request $request)
    {
        $filter=$request->validate(['company_code'=>'nullable|in:BKJB,MDMF,APB']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->queue($this->actor($request),'approver',$filter['company_code']??null)));
    }
    public function show(Request $request,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($request),$requestId)));
    }
    public function propose(Request $request,string $requestId)
    {
        $data=$request->validate([
            'expected_version'=>'required|integer|min:0',
            'idempotency_key'=>'required|string|min:8|max:100',
            'funding_treasury_account_id'=>'required|string|size:26',
            'reviewer_note'=>'nullable|string|max:2000',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->propose($this->actor($request),$requestId,$data),'Tambahan dana diajukan ke Finance Approver.'));
    }
    public function decide(Request $request,string $requestId)
    {
        $data=$request->validate([
            'expected_version'=>'required|integer|min:0','idempotency_key'=>'required|string|min:8|max:100',
            'decision'=>'required|in:APPROVE,REJECT','reason'=>'nullable|string|max:2000',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->decide($this->actor($request),$requestId,$data),'Keputusan Finance Approver tercatat.'));
    }
    public function release(Request $request,string $requestId)
    {
        $data=$request->validate([
            'expected_version'=>'required|integer|min:0','idempotency_key'=>'required|string|min:8|max:100',
            'amount'=>'required|string|regex:/^\d{1,18}(?:\.\d{1,2})?$/',
            'transferred_on'=>'required|date_format:Y-m-d',
            'bank_transfer_reference'=>'required|string|min:4|max:120',
            'note'=>'nullable|string|max:1000',
            'proof'=>'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->release($this->actor($request),$requestId,$data,$request->file('proof')),
            'Dana tambahan telah dicatat dan requester dapat mengonfirmasi.'));
    }
    public function confirm(Request $request,string $requestId)
    {
        $data=$request->validate([
            'expected_version'=>'required|integer|min:0','idempotency_key'=>'required|string|min:8|max:100',
            'confirmed'=>'required|accepted',
            'received_amount'=>'required|string|regex:/^\d{1,18}(?:\.\d{1,2})?$/',
            'note'=>'nullable|string|max:2000',
            'proof'=>'nullable|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->confirm($this->actor($request),$requestId,$data,$request->file('proof')),
            'Konfirmasi dana tambahan diterima. Menunggu final review Finance.'));
    }
    public function realizationDocument(Request $request,string $requestId,string $documentId)
    {
        return $this->safe(function() use ($request,$requestId,$documentId) {
            $row=$this->service->privateRealizationDocument($this->actor($request),$requestId,$documentId);
            $filename=preg_replace('/[\r\n\x00-\x1F\x7F]+/u','_',(string)$row->original_name);
            return Storage::disk('local')->download((string)$row->storage_path,$filename,[
                'Content-Type'=>(string)$row->mime_type,'Cache-Control'=>'private, no-store',
                'X-Content-Type-Options'=>'nosniff',
            ]);
        });
    }
    public function file(Request $request,string $requestId,string $type)
    {
        return $this->safe(function() use ($request,$requestId,$type) {
            $row=$this->service->privateProof($this->actor($request),$requestId,$type);
            $filename=preg_replace('/[\r\n\x00-\x1F\x7F]+/u','_',(string)$row->original_name);
            return Storage::disk('local')->download((string)$row->storage_path,$filename,[
                'Content-Type'=>(string)$row->mime_type,'Cache-Control'=>'private, no-store',
                'X-Content-Type-Options'=>'nosniff',
            ]);
        });
    }
    private function actor(Request $request): User
    {
        $user=$request->user();
        if (!$user || !(bool)$user->is_active) throw new AuthorizationException('Akun tidak aktif.');
        $token=strtolower((string)($user->currentAccessToken()?->name??''));
        if ($token==='pos'||str_starts_with($token,'pos:')) throw new AuthorizationException('Hanya sesi Backoffice.');
        return $user;
    }
    private function safe(callable $action)
    {
        try { return $action(); }
        catch (DomainException $e) {
            $message=$e->getMessage();
            $conflict=str_contains($message,'Versi')||str_contains($message,'Idempotency')
                ||str_contains($message,'sudah')||str_contains($message,'berubah')
                ||str_contains($message,'masih berjalan');
            return ApiResponse::error($message,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
