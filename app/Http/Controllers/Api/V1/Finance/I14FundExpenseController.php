<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpV11\I14FundExpensePostingService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class I14FundExpenseController extends Controller
{
    public function __construct(private readonly I14FundExpensePostingService $service) {}
    private function scope(Request $r):array
    {
        $scope=BackofficeOutletScope::resolve($r,FinanceOutletFilter::FILTER_ALL,false);
        return [array_values(array_filter(array_map('strval',$scope['outlet_ids']??[]))),
            (bool)$r->attributes->get('outlet_scope_can_adjust',false)&&!OutletScope::isLocked($r)];
    }
    private function assertRequest(Request $r,string $id):void
    {
        $row=DB::table('pur_v2_requests')->where('id',$id)->first(['outlet_id','company_code']);
        if(!$row)abort(404,'PRv2 tidak tersedia.');
        [$outlets,$corp]=$this->scope($r);
        if($row->outlet_id){if(!in_array((string)$row->outlet_id,$outlets,true))abort(403,'Outlet bukan scope pengguna.');}
        elseif(!$corp)abort(403,'Akses dokumen corporate tidak tersedia.');
    }
    private function assertCompany(Request $r,string $company,?string $outlet):void
    {
        [$outlets,$corp]=$this->scope($r);
        if($outlet){
            if(!in_array($outlet,$outlets,true)||!DB::table('finance_outlet_company_mappings')
                ->where('company_code',$company)->where('outlet_id',$outlet)->where('is_active',true)->exists())
                abort(403,'Scope outlet/PT tidak sesuai Access Matrix.');
        }elseif(!$corp)abort(403,'Akses mapping corporate tidak tersedia.');
    }
    private function safe(callable $cb)
    {
        try{return ApiResponse::ok($cb());}
        catch(InvalidArgumentException $e){return ApiResponse::error($e->getMessage(),'ERP_V11_I14_VALIDATION',422);}
    }
    public function list(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],'per_page'=>['nullable','integer','min:10','max:100']]);
        return $this->safe(function()use($r,$d){[$ids,$corp]=$this->scope($r);
            return $this->service->listing($d['company_code'],$ids,$corp,(int)($d['per_page']??30));});
    }
    public function maps(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],'outlet_id'=>['nullable','string','size:26']]);
        $this->assertCompany($r,$d['company_code'],$d['outlet_id']??null);
        return $this->safe(fn()=>$this->service->mapOptions($d['company_code'],$d['outlet_id']??null));
    }
    public function saveMap(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['nullable','string','size:26'],'role'=>['required',Rule::in(I14FundExpensePostingService::ROLES)],
            'v11_coa_id'=>['required','string','size:26'],'treasury_account_id'=>['nullable','string','max:80']]);
        $this->assertCompany($r,$d['company_code'],$d['outlet_id']??null);
        return $this->safe(fn()=>$this->service->saveMap($d,$r->user()?->id));
    }
    public function preview(Request $r,string $id)
    {
        $d=$r->validate(['stage'=>['required',Rule::in(I14FundExpensePostingService::STAGES)]]);
        $this->assertRequest($r,$id);
        return $this->safe(fn()=>$this->service->preview($id,$d['stage']));
    }
    public function stage(Request $r,string $id)
    {
        $d=$r->validate(['stage'=>['required',Rule::in(I14FundExpensePostingService::STAGES)],
            'confirm_evidence'=>['required','accepted'],'legacy_journal_checked'=>['required','accepted'],
            'reason'=>['required','string','min:10','max:1000']]);
        $this->assertRequest($r,$id);
        return $this->safe(fn()=>$this->service->stage($id,$d['stage'],$r->user()?->id,$d['reason']));
    }
}
