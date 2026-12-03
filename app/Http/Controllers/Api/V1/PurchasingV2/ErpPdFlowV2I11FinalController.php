<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\ErpPdFlowV2I11FinalService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

final class ErpPdFlowV2I11FinalController extends Controller
{
    public function __construct(private readonly ErpPdFlowV2I11FinalService $service) {}

    public function queue(Request $request,string $role)
    {
        $input=$request->validate(['company_code'=>'nullable|in:BKJB,MDMF,APB']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->queue($this->actor($request),$role,$input['company_code']??null)));
    }

    public function show(Request $request,string $role,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($request),$requestId,$role)));
    }

    public function prepare(Request $request,string $requestId)
    {
        $input=$request->validate($this->mutationRules());
        return $this->safe(fn()=>ApiResponse::ok($this->service->prepare($this->actor($request),$requestId,$input),
            'Realisasi SESUAI memasuki Final Review.'));
    }

    public function review(Request $request,string $requestId)
    {
        $input=$request->validate([...$this->mutationRules(),'note'=>'nullable|string|max:2000']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->review($this->actor($request),$requestId,$input),
            'Snapshot final dikunci dan diajukan ke Finance Approver.'));
    }

    public function decide(Request $request,string $requestId)
    {
        $input=$request->validate([...$this->mutationRules(),
            'decision'=>'required|in:APPROVE,REJECT','reason'=>'nullable|string|max:2000']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->decide($this->actor($request),$requestId,$input),
            'Keputusan tercatat. Approval membuat draft GR/SA; belum completed atau posting.'));
    }

    private function mutationRules():array
    {
        return ['expected_version'=>'required|integer|min:0',
            'idempotency_key'=>'required|string|min:8|max:100|regex:/^[a-zA-Z0-9:_.-]+$/'];
    }
    private function actor(Request $request):User
    {
        $actor=$request->user();
        if(!$actor||(bool)$actor->is_active!==true)throw new AuthorizationException('Akun tidak aktif.');
        $token=strtolower((string)($actor->currentAccessToken()?->name??''));
        if($token==='pos'||str_starts_with($token,'pos:'))throw new AuthorizationException('Sesi POS tidak berhak.');
        return $actor;
    }
    private function safe(callable $action)
    {
        try{return $action();}catch(DomainException $e){
            $message=$e->getMessage();
            $conflict=str_contains($message,'Versi')||str_contains($message,'Idempotency')
                ||str_contains($message,'sudah')||str_contains($message,'berubah');
            return ApiResponse::error($message,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
