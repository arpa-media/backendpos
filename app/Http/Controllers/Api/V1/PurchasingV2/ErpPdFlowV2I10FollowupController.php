<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\ErpPdFlowV2I10FollowupService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class ErpPdFlowV2I10FollowupController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I10FollowupService $service) {}

    public function show(Request $request,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($request),$requestId)));
    }

    public function saveBank(Request $request,string $requestId)
    {
        $input=$request->validate([
            ...$this->mutationRules(),
            'bank_name'=>'required|string|min:2|max:100',
            'account_holder'=>'required|string|min:3|max:150',
            'account_number'=>'required|string|min:6|max:35',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->saveBank($this->actor($request),$requestId,$input),
            'Rekening tujuan tercatat; menunggu verifikasi Finance.'));
    }

    public function verifyBank(Request $request,string $requestId)
    {
        $input=$request->validate([
            ...$this->mutationRules(),
            'verification_note'=>'required|string|min:5|max:1000',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->verifyBank($this->actor($request),$requestId,$input),
            'Rekening tujuan telah diverifikasi Finance.'));
    }

    public function respondCorrection(Request $request,string $requestId)
    {
        $input=$request->validate([
            ...$this->mutationRules(),
            'i09_snapshot_id'=>'required|string|size:26',
            'decision'=>'required|in:ACKNOWLEDGE,DISPUTE',
            'requester_note'=>'required|string|min:10|max:2000',
            'proof'=>'nullable|file|max:10240|mimes:pdf,jpg,jpeg,png,webp',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->respondCorrection($this->actor($request),$requestId,$input,$request->file('proof')),
            'Respons koreksi terkirim ke catatan review; belum mengubah realisasi asli.'));
    }

    public function proof(Request $request,string $requestId,string $responseId)
    {
        return $this->safe(function() use($request,$requestId,$responseId) {
            $doc=$this->service->privateProof($this->actor($request),$requestId,$responseId);
            return Storage::disk('local')->download($doc->storage_path,$doc->original_name,[
                'Content-Type'=>$doc->mime_type,'X-Content-Type-Options'=>'nosniff',
                'Cache-Control'=>'private, no-store',
            ]);
        });
    }

    private function mutationRules():array
    {
        return [
            'expected_version'=>'required|integer|min:0',
            'idempotency_key'=>'required|string|min:8|max:100|regex:/^[a-zA-Z0-9:_.-]+$/',
        ];
    }

    private function actor(Request $request):User
    {
        $actor=$request->user();
        if (!$actor||(bool)$actor->is_active!==true) throw new AuthorizationException('Akun tidak aktif.');
        $name=strtolower((string)($actor->currentAccessToken()?->name??''));
        if ($name==='pos'||str_starts_with($name,'pos:')) throw new AuthorizationException('Token POS tidak diizinkan.');
        return $actor;
    }

    private function safe(callable $call)
    {
        try {return $call();}
        catch (DomainException $e) {
            $msg=$e->getMessage();
            $conflict=str_contains($msg,'Versi')||str_contains($msg,'Idempotency')
                ||str_contains($msg,'sudah')||str_contains($msg,'berganti');
            return ApiResponse::error($msg,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
