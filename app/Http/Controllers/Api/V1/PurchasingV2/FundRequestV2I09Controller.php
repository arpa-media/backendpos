<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2ReleaseService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class FundRequestV2I09Controller extends Controller
{
    public function __construct(private readonly FundRequestV2ReleaseService $service) {}

    public function queue(Request $request)
    {
        $filters=$request->validate(['company_code'=>'nullable|string|max:32',
            'chamber_code'=>'nullable|string|max:40']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->queue($this->actor($request),
            $filters['company_code']??null,$filters['chamber_code']??null)));
    }
    public function show(Request $request,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($request),$requestId)));
    }
    public function confirm(Request $request,string $requestId)
    {
        $fields=$request->validate([
            'expected_version'=>'required|integer|min:0',
            'idempotency_key'=>'required|string|min:8|max:100',
            'amount'=>'required|string|regex:/^\\d{1,18}(?:\\.\\d{1,2})?$/',
            'transferred_on'=>'required|date_format:Y-m-d',
            'bank_transfer_reference'=>'required|string|min:4|max:120',
            'funding_treasury_account_id'=>['nullable','regex:/^[0-9A-HJKMNP-TV-Z]{26}$/D'], // ERP_RA_V1_I18C_HF04_ADVANCE_BANK_CHOICE
            'note'=>'nullable|string|max:1000',
            'proof'=>'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
        ]);
        $proof=$request->file('proof');
        if (!$proof) throw new DomainException('Bukti transfer wajib diunggah.');
        return $this->safe(fn()=>ApiResponse::ok($this->service->release(
            $this->actor($request),$requestId,$fields,$proof),
            'Bukti transfer dicatat dan status PO menjadi Funds Released.'));
    }
    public function proof(Request $request,string $requestId)
    {
        return $this->safe(function () use ($request,$requestId) {
            $row=$this->service->proof($this->actor($request),$requestId);
            return Storage::disk('local')->download((string)$row->proof_storage_path,
                preg_replace('/[\\r\\n\\x00-\\x1F\\x7F]+/u','_',(string)$row->proof_original_name),
                ['Content-Type'=>(string)$row->proof_mime_type,
                    'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
        });
    }
    public function requesterReadiness(Request $request,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->requesterReadiness(
            $this->actor($request),$requestId)));
    }
    private function actor(Request $request): User
    {
        $actor=$request->user();
        if (!$actor || !(bool)$actor->is_active) throw new AuthorizationException('User tidak aktif.');
        $name=strtolower((string)($actor->currentAccessToken()?->name??''));
        if ($name==='pos' || str_starts_with($name,'pos:')) {
            throw new AuthorizationException('Hanya sesi Backoffice diizinkan.');
        }
        return $actor;
    }
    private function safe(callable $callback)
    {
        try {return $callback();}
        catch (DomainException $e) {
            $message=$e->getMessage();
            $conflict=str_contains($message,'Versi')||str_contains($message,'Idempotency')
                ||str_contains($message,'sudah')||str_contains($message,'berubah');
            return ApiResponse::error($message,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
