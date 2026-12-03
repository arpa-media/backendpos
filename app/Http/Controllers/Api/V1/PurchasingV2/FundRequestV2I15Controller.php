<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2GaReviewService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

final class FundRequestV2I15Controller extends Controller
{
    public function __construct(private readonly FundRequestV2GaReviewService $service) {}

    public function queue(Request $req) {
        $in=$req->validate(['company_code'=>'nullable|in:BKJB,MDMF,APB']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->queue($this->actor($req),$in['company_code']??null)));
    }
    public function show(Request $req,string $requestId) {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($req),$requestId)));
    }
    public function decide(Request $req,string $requestId) {
        $in=$req->validate([...$this->common(),'decision'=>'required|in:SUBMIT,RETURN',
            'reason'=>'nullable|string|max:2000',
            'vendor_name'=>'required_if:decision,SUBMIT|nullable|string|max:180',
            'warranty_months'=>'nullable|integer|min:0|max:240',
            'warranty_note'=>'nullable|string|max:1000',
            'ga_notes'=>'nullable|string|max:2000',
            'items'=>'required_if:decision,SUBMIT|nullable|array|min:1|max:200',
            'items.*.request_item_id'=>'required_with:items|string|size:26',
            'items.*.estimated_unit_price'=>'required_with:items|string|regex:/^\d{1,12}(?:\.\d{1,2})?$/']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->decide($this->actor($req),$requestId,$in)));
    }
    public function reopen(Request $req,string $requestId) {
        $in=$req->validate($this->common());
        return $this->safe(fn()=>ApiResponse::ok($this->service->reopen($this->actor($req),$requestId,$in)));
    }
    public function confirm(Request $req,string $requestId) {
        $in=$req->validate([...$this->common(),'note'=>'nullable|string|max:2000']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->confirmCompletion($this->actor($req),$requestId,$in)));
    }
    private function common():array {
        return ['expected_version'=>'required|integer|min:0',
            'idempotency_key'=>'required|string|min:8|max:100|regex:/^[A-Za-z0-9:_.-]+$/'];
    }
    private function actor(Request $req):User {
        $actor=$req->user();
        if(!$actor||!$actor->is_active) throw new AuthorizationException('Akun tidak aktif.');
        $token=strtolower((string)($actor->currentAccessToken()?->name??''));
        if($token==='pos'||str_starts_with($token,'pos:')) throw new AuthorizationException('Sesi POS Android tidak diizinkan.');
        return $actor;
    }
    private function safe(callable $fn) {
        try {return $fn();}
        catch(DomainException $e){
            $m=$e->getMessage();$conflict=str_contains($m,'Versi')||str_contains($m,'Idempotency')||str_contains($m,'sudah')||str_contains($m,'berubah');
            return ApiResponse::error($m,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
