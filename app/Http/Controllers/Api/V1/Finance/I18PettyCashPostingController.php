<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpV11\I18PettyCashPostingService as Engine;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class I18PettyCashPostingController extends Controller
{
    public function __construct(private readonly Engine $engine) {}
    private function run(callable $callback)
    {
        try {return ApiResponse::ok($callback());}
        catch (InvalidArgumentException $e) {return ApiResponse::error($e->getMessage(),'ERP_V11_I18_BLOCKED',422);}
    }
    private function outlets(Request $r): array
    {
        $scope=BackofficeOutletScope::resolve($r,FinanceOutletFilter::FILTER_ALL,true);
        return array_values(array_unique(array_map('strval',$scope['outlet_ids']??[])));
    }
    private function authorized(Request $r,string $outlet):void
    {
        abort_unless(in_array($outlet,$this->outlets($r),true),403,'Outlet di luar Access Matrix pengguna.');
    }
    private function readOutlets():array
    {
        return \Illuminate\Support\Facades\DB::table('finance_outlet_company_mappings as m')
            ->join('outlets as o','o.id','=','m.outlet_id')
            ->where('m.is_active',true)->where('o.is_active',true)
            ->pluck('m.outlet_id')->map(fn($id)=>(string)$id)->unique()->values()->all();
    }
    private function authorizedView(string $outlet):void
    {
        abort_unless(in_array($outlet,$this->readOutlets(),true),404,'Outlet Finance tidak aktif.');
    }
    public function sources(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['nullable','string','max:36'],'limit'=>['nullable','integer','min:1','max:50']]);
        if(!empty($d['outlet_id']))$this->authorizedView($d['outlet_id']);
        return $this->run(fn()=> $this->engine->listing($d['company_code'],$this->readOutlets(),$d['outlet_id']??null,(int)($d['limit']??30)));
    }
    public function maps(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['required','string','max:36']]);
        $this->authorizedView($d['outlet_id']);
        return $this->run(fn()=>$this->engine->maps($d['company_code'],$d['outlet_id']));
    }
    public function saveMap(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['required','string','max:36'],
            'role'=>['required',Rule::in(Engine::ROLES)],'v11_coa_id'=>['required','string','max:36']]);
        $this->authorized($r,$d['outlet_id']);
        return $this->run(fn()=>$this->engine->saveMap($d['company_code'],$d['outlet_id'],$d['role'],$d['v11_coa_id'],
            (string)$r->user()?->getAuthIdentifier()));
    }
    private function payload(Request $r,bool $stage):array
    {
        return $r->validate(['source_type'=>['required',Rule::in(Engine::TYPES)],
            'reference_id'=>['required','string','max:36'],'amount'=>['required','string','max:32'],
            'expense_coa_id'=>['nullable','string','max:36'],
            'bank_reference'=>[$stage?'required_if:source_type,TOPUP':'nullable','string','max:120'],
            'reason'=>[$stage?'required':'nullable','string','min:10','max:2000'],
            'evidence'=>[$stage?'required':'nullable','file','max:5120','mimes:pdf,jpg,jpeg,png'],
            'confirm_bank'=>[$stage?'required':'nullable','accepted'],
            'confirm_legacy'=>[$stage?'required':'nullable','accepted']]);
    }
    private function scoped(Request $r,bool $stage)
    {
        $d=$this->payload($r,$stage);
        return $this->run(function()use($r,$d,$stage){
            $preview=$this->engine->preview($d['source_type'],$d['reference_id'],$d['amount'],$d['expense_coa_id']??null);
            if($stage)$this->authorized($r,$preview['source']['outlet_id']);
            else $this->authorizedView($preview['source']['outlet_id']);
            if(!$stage)return $preview;
            return $this->engine->stage($d['source_type'],$d['reference_id'],$d['amount'],
                $d['expense_coa_id']??null,(string)($d['bank_reference']??''),
                $d['reason'],$d['evidence'],(string)$r->user()?->getAuthIdentifier());
        });
    }
    public function preview(Request $r){return $this->scoped($r,false);}
    public function stage(Request $r){return $this->scoped($r,true);}
    public function balance(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['required','string','max:36'],'business_date'=>['required','date_format:Y-m-d']]);
        $this->authorizedView($d['outlet_id']);
        return $this->run(fn()=>$this->engine->position($d['company_code'],$d['outlet_id'],$d['business_date']));
    }
    public function countCash(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['required','string','max:36'],'business_date'=>['required','date_format:Y-m-d'],
            'physical_cash'=>['required','string','max:32'],
            'note'=>['required','string','min:10','max:2000']]);
        $this->authorized($r,$d['outlet_id']);
        return $this->run(fn()=>$this->engine->countCash($d['company_code'],$d['outlet_id'],$d['business_date'],
            $d['physical_cash'],$d['note'],(string)$r->user()?->getAuthIdentifier()));
    }
}
