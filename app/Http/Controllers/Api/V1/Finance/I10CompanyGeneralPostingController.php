<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpV11\I10GeneralPostingBridgeService;
use App\Services\Finance\FinanceGeneralPostingService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class I10CompanyGeneralPostingController extends Controller
{
    public function __construct(private readonly I10GeneralPostingBridgeService $bridge,private readonly FinanceGeneralPostingService $general) {}

    public function options(Request $r)
    {
        $company=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB']])['company_code'];
        return $this->safe(function()use($r,$company){$this->assertCompanyScope($r,$company);return ApiResponse::ok($this->bridge->options($company));});
    }
    public function index(Request $r)
    {
        $d=$r->validate(['company_code'=>['nullable','in:BKJB,MDMF,APB'],'limit'=>['nullable','integer','min:1','max:100']]);
        [$ids,$corporate]=$this->scope($r);
        return $this->safe(fn()=>ApiResponse::ok(['items'=>$this->bridge->listing($ids,$corporate,$d['company_code']??'',(int)($d['limit']??30))]));
    }
    public function preview(Request $r)
    {
        $d=$this->validated($r);
        return $this->safe(function()use($r,$d){
            $this->assertScope($r,$d['outlet_id']??null);
            $p=$this->bridge->prepare($d['company_code'],$d['outlet_id']??null,$d['lines']);
            return ApiResponse::ok(['lines'=>$p['lines'],'total_debit'=>$p['total_debit'],'total_credit'=>$p['total_credit'],'company_code'=>$p['scope']['company_code']]);
        });
    }
    public function stage(Request $r)
    {
        $d=$this->validated($r);
        return $this->safe(function()use($r,$d){$this->assertScope($r,$d['outlet_id']??null);
            return ApiResponse::ok($this->bridge->stage($d,$r->user()?->id),'Draft ERP V11 masuk ke General Posting.',201);
        });
    }
    public function show(Request $r,string $id)
    {
        return $this->safe(function()use($r,$id){$g=$this->bridge->ensureI10($id);$this->assertScope($r,$g->outlet_id);
            return ApiResponse::ok($this->general->show($id));
        });
    }
    public function correct(Request $r,string $id)
    {
        $d=$r->validate(['reason'=>['required','string','min:10','max:2000'],
            'expected_fingerprint'=>['required','string','size:64'],
            'business_date'=>['nullable','date_format:Y-m-d'],
            'journal_date'=>['nullable','date_format:Y-m-d'],
            'description'=>['nullable','string','max:5000'],
            'reference_no'=>['nullable','string','max:120'],
            'lines'=>['required','array','min:2','max:100'],
            'lines.*.v11_coa_id'=>['required','string','size:26'],
            'lines.*.debit'=>['required','numeric','min:0'],
            'lines.*.credit'=>['required','numeric','min:0'],
            'lines.*.description'=>['nullable','string','max:2000'],
        ]);
        return $this->safe(function()use($r,$id,$d){
            $g=$this->bridge->ensureI10($id);$this->assertScope($r,$g->outlet_id);
            $p=$this->bridge->prepare((string)$g->company_code,$g->outlet_id?(string)$g->outlet_id:null,$d['lines']);
            $this->general->correctDraft($id,[...$d,'lines'=>array_map(fn($l)=>[
                'account_id'=>$l['legacy_coa_id'],'debit'=>$l['debit'],'credit'=>$l['credit'],'description'=>$l['description']
            ],$p['lines'])],$r->user()?->id);
            return ApiResponse::ok($this->general->show($id),'Koreksi draft tersimpan.');
        });
    }
    public function post(Request $r,string $id)
    {
        $d=$r->validate(['expected_fingerprint'=>['required','string','size:64']]);
        return $this->safe(function()use($r,$id,$d){$g=$this->bridge->ensureI10($id);$this->assertScope($r,$g->outlet_id);
            return ApiResponse::ok($this->general->postOne($id,$r->user()?->id,$d['expected_fingerprint']));
        });
    }
    public function reopen(Request $r,string $id)
    {
        $d=$r->validate(['reason'=>['required','string','min:10','max:2000']]);
        return $this->safe(function()use($r,$id,$d){$g=$this->bridge->ensureI10($id);$this->assertScope($r,$g->outlet_id);
            $this->general->reopen($id,$d['reason'],$r->user()?->id);
            return ApiResponse::ok(['id'=>$id],'Reversal dibuat; draft dapat direvisi.');
        });
    }
    public function destroy(Request $r,string $id)
    {
        return $this->safe(function()use($r,$id){$g=$this->bridge->ensureI10($id);$this->assertScope($r,$g->outlet_id);
            $this->general->destroyDraft($id);return ApiResponse::ok(['id'=>$id],'Draft dihapus (tanpa histori posted).');
        });
    }
    private function validated(Request $r):array
    {
        return $r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['nullable','string','size:26','exists:outlets,id'],
            'source_module'=>['required','in:PENJUALAN,BIAYA,HPP,PERSEDIAAN,PAYROLL,SETTLEMENT,TRANSFER,MANUAL,OTHER'],
            'source_identity'=>['required','string','max:110'],
            'business_date'=>['required','date_format:Y-m-d'],
            'journal_date'=>['nullable','date_format:Y-m-d'],
            'marking'=>['nullable','in:MARKING,UNMARKING'],
            'reference_no'=>['nullable','string','max:120'],
            'description'=>['required','string','max:5000'],
            'lines'=>['required','array','min:2','max:100'],
            'lines.*.v11_coa_id'=>['required','string','size:26'],
            'lines.*.debit'=>['required','numeric','min:0'],
            'lines.*.credit'=>['required','numeric','min:0'],
            'lines.*.description'=>['nullable','string','max:2000'],
        ]);
    }
    private function scope(Request $r):array
    {
        $s=BackofficeOutletScope::resolve($r,FinanceOutletFilter::FILTER_ALL,false);
        $ids=array_values(array_filter(array_map('strval',$s['outlet_ids']??[])));
        $corporate=(bool)$r->attributes->get('outlet_scope_can_adjust',false)&&!OutletScope::isLocked($r);
        return [$ids,$corporate];
    }
    private function assertCompanyScope(Request $r,string $company):void
    {
        [$ids,$corp]=$this->scope($r);
        if ($corp) return;
        if (!$ids || !\Illuminate\Support\Facades\DB::table('finance_outlet_company_mappings')
            ->whereIn('outlet_id',$ids)->where('company_code',$company)->where('is_active',true)->exists()) {
            throw new InvalidArgumentException('PT di luar scope Finance user.');
        }
    }
    private function assertScope(Request $r,?string $outlet):void
    {
        [$ids,$corp]=$this->scope($r);
        if ($outlet!==null&&$outlet!==''&&!in_array($outlet,$ids,true))throw new InvalidArgumentException('Outlet di luar scope finance user.');
        if (($outlet===null||$outlet==='')&&!$corp)throw new InvalidArgumentException('Akses scope PT/corporate tidak tersedia.');
    }
    private function safe(callable $fn){try{return $fn();}catch(InvalidArgumentException $e){return ApiResponse::error($e->getMessage(),'ERP_V11_I10_INVALID',422);}}
}
