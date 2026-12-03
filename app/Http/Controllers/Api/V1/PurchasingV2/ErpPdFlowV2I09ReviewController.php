<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\ErpPdFlowV2I09ReviewService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

final class ErpPdFlowV2I09ReviewController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I09ReviewService $service) {}

    public function show(Request $request,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($request),$requestId)));
    }

    public function save(Request $request,string $requestId)
    {
        $input=$request->validate([
            'expected_version'=>'required|integer|min:0',
            'idempotency_key'=>'required|string|min:8|max:100|regex:/^[a-zA-Z0-9:_.-]+$/',
            'lines'=>'required|array|min:1|max:200',
            'lines.*.request_item_id'=>'required|string|size:26',
            'lines.*.actual_qty'=>'required|string|max:20',
            'lines.*.adjusted_amount'=>'required|string|max:24',
            'lines.*.note'=>'nullable|string|max:500',
            'discount_amount'=>'required|string|regex:/^\d{1,18}(?:\.\d{1,2})?$/',
            'deduction_amount'=>'required|string|regex:/^\d{1,18}(?:\.\d{1,2})?$/',
            'dpp'=>'required|string|regex:/^\d{1,18}(?:\.\d{1,2})?$/',
            'ppn_rate_bps'=>'required|integer|between:0,10000',
            'pph_rate_bps'=>'required|integer|between:0,10000',
            'required_documents'=>'present|array|max:6',
            'required_documents.*'=>'required|in:NPWP,KTP,FAKTUR,FAKTUR_PAJAK,NOTA_KWITANSI,LAINNYA',
            'reviewer_note'=>'nullable|string|max:2000',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->save($this->actor($request),$requestId,$input),
            'Snapshot penyesuaian Finance Reviewer tercatat, tanpa posting.'));
    }

    private function actor(Request $request):User
    {
        $actor=$request->user();
        if (!$actor||(bool)$actor->is_active!==true) throw new AuthorizationException('Akun tidak aktif.');
        $token=strtolower((string)($actor->currentAccessToken()?->name??''));
        if ($token==='pos'||str_starts_with($token,'pos:')) throw new AuthorizationException('Sesi POS tidak diizinkan.');
        return $actor;
    }

    private function safe(callable $call)
    {
        try {return $call();}
        catch (DomainException $e) {
            $message=$e->getMessage();
            $conflict=str_contains($message,'Versi')||str_contains($message,'Idempotency')
                ||str_contains($message,'sudah')||str_contains($message,'berubah');
            return ApiResponse::error($message,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
