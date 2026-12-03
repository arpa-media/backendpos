<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\{FundRequestV2FinalService,FundRequestV2MatrixAccessService};
use App\Support\PurchasingV2\FundRequestV2GrPdf;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class FundRequestV2I14Controller extends Controller
{
    public function __construct(private readonly FundRequestV2FinalService $service,
        private readonly FundRequestV2MatrixAccessService $access) {}

    public function queue(Request $req,string $role)
    {
        $in=$req->validate(['company_code'=>'nullable|in:BKJB,MDMF,APB']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->queue($this->actor($req),$role,$in['company_code']??null)));
    }
    public function show(Request $req,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($req),$requestId)));
    }
    public function prepare(Request $req,string $requestId)
    {
        $in=$req->validate($this->common());
        return $this->safe(fn()=>ApiResponse::ok($this->service->prepareEqual($this->actor($req),$requestId,$in)));
    }
    public function review(Request $req,string $requestId)
    {
        $in=$req->validate([...$this->common(),'note'=>'nullable|string|max:2000']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->review($this->actor($req),$requestId,$in)));
    }
    public function decide(Request $req,string $requestId)
    {
        $in=$req->validate([...$this->common(),
            'decision'=>'required|in:APPROVE,REJECT','reason'=>'nullable|string|max:2000']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->decide($this->actor($req),$requestId,$in)));
    }
    public function settle(Request $req,string $requestId)
    {
        $in=$req->validate([...$this->common(),
            'expense_coa_id'=>'required|string|size:26',
            'advance_coa_id'=>'required|string|size:26',
            'vat_coa_id'=>'nullable|string|size:26',
            'marking'=>'required|in:MARKING,UNMARKING']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->settle($this->actor($req),$requestId,$in)));
    }
    public function gr(Request $req,string $requestId,FundRequestV2GrPdf $renderer)
    {
        return $this->safe(function()use($req,$requestId,$renderer){
            $actor=$this->actor($req);
            $doc=FundRequestV2::query()->whereKey($requestId)->firstOrFail();
            $this->access->assertCanView($doc,$actor);
            // GR requires an existing fully approved document; no on-demand generation.
            $gr=DB::table('pur_v2_goods_receipts')->where('request_id',$requestId)->first();
            if(!$gr) throw new DomainException('GR belum disahkan oleh Finance Approver.');
            return response($renderer->render($gr),200,[
                'Content-Type'=>'application/pdf',
                'Content-Disposition'=>'attachment; filename="'.preg_replace('/[^A-Za-z0-9_-]/','_', (string)$gr->goods_receipt_number).'.pdf"',
                'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff',
            ]);
        });
    }
    private function common():array
    {
        return ['expected_version'=>'required|integer|min:0',
            'idempotency_key'=>'required|string|min:8|max:100|regex:/^[a-zA-Z0-9:_.-]+$/'];
    }
    private function actor(Request $req):User
    {
        $user=$req->user();
        if(!$user||!$user->is_active) throw new AuthorizationException('Akun Backoffice tidak aktif.');
        $token=strtolower((string)($user->currentAccessToken()?->name??''));
        if($token==='pos'||str_starts_with($token,'pos:')) throw new AuthorizationException('Token Android POS tidak diizinkan.');
        return $user;
    }
    private function safe(callable $fn)
    {
        try{return $fn();}
        catch(DomainException $e){
            $message=$e->getMessage();$conflict=str_contains($message,'Versi')||str_contains($message,'sudah')
                ||str_contains($message,'Idempotency')||str_contains($message,'berubah');
            return ApiResponse::error($message,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
