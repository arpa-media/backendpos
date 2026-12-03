<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpV11\I17HppCategoryPostingService as Engine;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class I17HppCategoryPostingController extends Controller
{
    public function __construct(private readonly Engine $service) {}
    private function guard(callable $job)
    {
        try{return ApiResponse::ok($job());}
        catch(InvalidArgumentException $exception){return ApiResponse::error($exception->getMessage(),'ERP_V11_I17_BLOCKED',422);}
    }
    private function outletIds(Request $r):array
    {
        // Finance view permission grants cross-PT visibility; this is not a
        // mutation authorization list (assertOutlet still guards writes).
        return DB::table('outlets')->pluck('id')->map(fn($id)=>(string)$id)->all();
    }
    private function assertOutlet(Request $r,string $outlet):void
    {
        $scope=BackofficeOutletScope::resolve($r,FinanceOutletFilter::FILTER_ALL,false);
        $allowed=array_values(array_map('strval',$scope['outlet_ids']??[]));
        // Even corporate users must choose an outlet within their actual permitted list.
        if (!in_array($outlet,$allowed,true))abort(403,'Outlet tidak berada dalam scope Finance pengguna.');
    }
    private function payload(Request $r,bool $stage):array
    {
        $d=$r->validate([
            'source_type'=>['required',Rule::in(Engine::TYPES)],
            'reference_id'=>['required','string','max:80'],
            'allocations'=>['nullable','array','max:4'],
            'allocations.*.category'=>['required_with:allocations','string',Rule::in(Engine::CATEGORIES)],
            'allocations.*.amount'=>['required_with:allocations','string','max:32'],
            'category_evidence_ref'=>['nullable','string','max:300'],
            'reason'=>[$stage?'required':'nullable','string','min:10','max:2000'],
            'confirm_source'=>[$stage?'required':'nullable','accepted'],
            'confirm_no_duplicate'=>[$stage?'required':'nullable','accepted'],
        ]);
        return $d;
    }
    private function scoped(Request $r,array $data, bool $stage)
    {
        // Preview resolves the canonical outlet from source; do not trust any client-provided PT/outlet.
        return $this->guard(function()use($r,$data,$stage){
            $p=$this->service->preview($data['source_type'],$data['reference_id'],$data);
            if ($stage) $this->assertOutlet($r,(string)$p['source']['outlet_id']);
            return $stage?$this->service->stage($data['source_type'],$data['reference_id'],$data,
                (string)$r->user()?->getAuthIdentifier()):$p;
        });
    }
    public function list(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['nullable','string','size:26'],'limit'=>['nullable','integer','min:1','max:50']]);
        return $this->guard(fn()=>$this->service->listing($d['company_code'],$this->outletIds($r),$d['outlet_id']??null,(int)($d['limit']??30)));
    }
    public function info(Request $r,string $type,string $id)
    {
        if (!in_array($type,Engine::TYPES,true))abort(404);
        return $this->guard(function()use($r,$type,$id){
            $source=$this->service->inspect($type,$id);
            return $source;
        });
    }
    public function maps(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['required','string','size:26']]);
        return $this->guard(fn()=>$this->service->mapOptions($d['company_code'],$d['outlet_id']));
    }
    public function saveMap(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['required','string','size:26'], 'role'=>['required',Rule::in(Engine::ROLES)],
            'v11_coa_id'=>['required','string','size:26']]);
        $this->assertOutlet($r,$d['outlet_id']);
        return $this->guard(fn()=>$this->service->saveMap($d,(string)$r->user()?->getAuthIdentifier()));
    }
    public function preview(Request $r){return $this->scoped($r,$this->payload($r,false),false);}
    public function stage(Request $r)
    {
        // Close the old I10/legacy-CoA draft lane. Native F10 uses frozen V11
        // lines and its own outlet-scoped, Spatie-protected /cogs/f10/draft.
        return ApiResponse::error('Draft HPP legacy dinonaktifkan. Gunakan F10 CoA V11.', 'F10_LEGACY_DRAFT_LOCKED', 409);
    }
}
