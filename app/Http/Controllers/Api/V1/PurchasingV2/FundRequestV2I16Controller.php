<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2ReimburseService;
use App\Support\PurchasingV2\FundRequestV2I12ReceiptPdf;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class FundRequestV2I16Controller extends Controller
{
    public function __construct(private readonly FundRequestV2ReimburseService $service) {}
    public function queue(Request $request) {
        $in=$request->validate(['role'=>'required|in:REQUESTER,EXECUTIVE,GA,REVIEWER,APPROVER,RELEASE','company_code'=>'nullable|in:BKJB,MDMF,APB',
            'chamber_code'=>'nullable|in:OPERASIONAL,HUMAN_RESOURCE,GENERAL_AFFAIR,FINANCE,PURCHASING,BRAND,EXECUTIVE,WAREHOUSE']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->queue($this->actor($request),$in['role'],$in['company_code']??null,$in['chamber_code']??null)));
    }
    public function show(Request $request,string $id) {return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($request),$id)));}
    public function create(Request $request,string $slug) {
        $in=$request->validate([...$this->draftRules(),'client_request_key'=>'required|string|min:8|max:100|regex:/^[A-Za-z0-9._:-]+$/']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->create($this->actor($request),$slug,$in)));
    }
    public function update(Request $request,string $id) {
        $in=$request->validate([...$this->draftRules(),...$this->common()]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->update($this->actor($request),$id,$in)));
    }
    public function upload(Request $request,string $id) {
        $in=$request->validate([...$this->common(),'kind'=>'required|in:INVOICE,PERSONAL_PAYMENT,SUPPORT',
            'file'=>'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->upload($this->actor($request),$id,$in['kind'],$request->file('file'),$in)));
    }
    public function submit(Request $request,string $id) {
        $in=$request->validate($this->common());
        return $this->safe(fn()=>ApiResponse::ok($this->service->submit($this->actor($request),$id,$in)));
    }
    public function decide(Request $request,string $id,string $role) {
        $in=$request->validate([...$this->common(),'decision'=>'required|in:APPROVE,REJECT','reason'=>'nullable|string|max:2000',
            'treasury_account_id'=>'nullable|string|max:80','planned_transfer_on'=>'nullable|date_format:Y-m-d',
            'vendor_name'=>'nullable|string|max:180','payee_verified'=>'nullable|boolean']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->decide($this->actor($request),$id,$role,$in)));
    }
    public function reopen(Request $request,string $id) {
        $in=$request->validate($this->common());
        return $this->safe(fn()=>ApiResponse::ok($this->service->reopen($this->actor($request),$id,$in)));
    }
    public function payout(Request $request,string $id) {
        $in=$request->validate([...$this->common(),'transferred_on'=>'required|date_format:Y-m-d',
            'bank_reference'=>'required|string|min:5|max:120','treasury_account_id'=>'nullable|string|max:80',
            'payee_verified'=>'nullable|boolean',
            'file'=>'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240']);
        $in['payee_verified']=(bool)($in['payee_verified']??false);
        return $this->safe(fn()=>ApiResponse::ok($this->service->payout($this->actor($request),$id,$in,$request->file('file'))));
    }
    public function confirm(Request $request,string $id) {
        $in=$request->validate([...$this->common(),'received'=>'required|accepted']);
        $in['received']=true;
        return $this->safe(fn()=>ApiResponse::ok($this->service->p09Confirm($this->actor($request),$id,$in)));
    }
    public function resubmit(Request $request,string $id) {
        $in=$request->validate($this->common());
        return $this->safe(fn()=>ApiResponse::ok($this->service->p09Resubmit($this->actor($request),$id,$in)));
    }
    public function receipt(Request $request,string $id,FundRequestV2I12ReceiptPdf $pdf) {
        return $this->safe(function()use($request,$id,$pdf){
            $record=$this->service->p09Receipt($this->actor($request),$id);
            return response($pdf->render($record),200,[
                'Content-Type'=>'application/pdf',
                'Content-Disposition'=>'inline; filename="'.$record['number'].'-REIMBURSE.pdf"',
                'X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store',
            ]);
        });
    }
    public function download(Request $request,string $id,string $documentId) {
        $item=$this->service->document($this->actor($request),$id,$documentId);
        $disk=Storage::disk($item['disk']);
        if(!$disk->exists($item['path'])) abort(404,'Berkas tidak tersedia.');
        return $disk->download($item['path'],$item['name'],['Cache-Control'=>'no-store, private']);
    }
    private function draftRules():array {
        return [
            'category_code'=>'required|in:PURCHASE,ASSET,SERVICE,TRANSPORT_ACCOMMODATION,RESEARCH_TRAINING',
            'company_code'=>'required|in:BKJB,MDMF,APB','scope_type'=>'required|in:COMPANY,OUTLET',
            'outlet_id'=>'nullable|string|max:64','payee_bank'=>'required|string|min:2|max:120',
            'payee_name'=>'required|string|min:3|max:180','payee_account_number'=>'required|string|min:6|max:32',
            'paid_by_requester_on'=>'required|date_format:Y-m-d','purpose_note'=>'nullable|string|max:2000',
            'lines'=>'required|array|min:1|max:100','lines.*.item_name'=>'required|string|min:2|max:255',
            'lines.*.qty'=>'required|string|max:20','lines.*.uom'=>'required|string|max:64',
            'lines.*.paid_unit_price'=>'required|string|max:30','lines.*.notes'=>'nullable|string|max:1000',
        ];
    }
    private function common():array {
        return ['expected_version'=>'required|integer|min:0','idempotency_key'=>'required|string|min:8|max:100|regex:/^[A-Za-z0-9._:-]+$/'];
    }
    private function actor(Request $request):User {
        $user=$request->user();
        if(!$user||!$user->is_active) throw new AuthorizationException('Akun tidak aktif.');
        $token=strtolower((string)($user->currentAccessToken()?->name??''));
        if($token==='pos'||str_starts_with($token,'pos:')) throw new AuthorizationException('Sesi kasir Android tidak diizinkan.');
        return $user;
    }
    private function safe(callable $callback) {
        try{return $callback();}
        catch(DomainException $e){
            $message=$e->getMessage();
            $conflict=str_contains($message,'Versi')||str_contains($message,'Idempotency')||str_contains($message,'sudah');
            return ApiResponse::error($message,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
