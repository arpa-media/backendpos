<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2RealizationService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use JsonException;

final class FundRequestV2I10Controller extends Controller
{
    public function __construct(private readonly FundRequestV2RealizationService $service) {}

    public function show(Request $request,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($request),$requestId)));
    }
    public function submit(Request $request,string $requestId)
    {
        $data=$request->validate([
            'expected_version'=>'required|integer|min:0',
            'idempotency_key'=>'required|string|min:8|max:100',
            'classification'=>'required|in:SESUAI,KURANG,LEBIH',
            'difference_amount'=>'required|string|regex:/^\d{1,18}(?:\.\d{1,2})?$/',
            'requester_note'=>'nullable|string|max:2000',
            'lines'=>'required|string|max:100000',
            'invoice'=>'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
            'support'=>'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
        ]);
        try { $decoded=json_decode($data['lines'],true,64,JSON_THROW_ON_ERROR); }
        catch (JsonException $e) { return ApiResponse::error('Format JSON baris realisasi tidak valid.','PUR_V2_VALIDATION',422); }
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return ApiResponse::error('Baris realisasi harus berupa daftar.','PUR_V2_VALIDATION',422);
        }
        $data['lines']=$decoded;
        return $this->safe(fn()=>ApiResponse::ok($this->service->submit(
            $this->actor($request),$requestId,$data,
            ['invoice'=>$request->file('invoice'),'support'=>$request->file('support')]),
            'Realisasi terkirim untuk review Finance.'));
    }
    public function document(Request $request,string $requestId,string $documentId)
    {
        return $this->safe(function () use ($request,$requestId,$documentId) {
            $row=$this->service->privateDocument($this->actor($request),$requestId,$documentId);
            $filename=preg_replace('/[\r\n\x00-\x1F\x7F]+/u','_',(string)$row->original_name);
            return Storage::disk('local')->download((string)$row->storage_path,$filename,
                ['Content-Type'=>(string)$row->mime_type,'Cache-Control'=>'private, no-store',
                    'X-Content-Type-Options'=>'nosniff']);
        });
    }
    private function actor(Request $request): User
    {
        $actor=$request->user();
        if (!$actor || !(bool)$actor->is_active) throw new AuthorizationException('User tidak aktif.');
        $tokenName=strtolower((string)($actor->currentAccessToken()?->name??''));
        if ($tokenName==='pos'||str_starts_with($tokenName,'pos:')) {
            throw new AuthorizationException('Hanya sesi Backoffice diizinkan.');
        }
        return $actor;
    }
    private function safe(callable $callback)
    {
        try { return $callback(); }
        catch (DomainException $e) {
            $message=$e->getMessage();
            $conflict=str_contains($message,'Versi')||str_contains($message,'Idempotency')
                ||str_contains($message,'sudah')||str_contains($message,'berubah');
            return ApiResponse::error($message,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
