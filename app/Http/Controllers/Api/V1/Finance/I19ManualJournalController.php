<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpV11\I19ManualJournalService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class I19ManualJournalController extends Controller
{
    public function __construct(private readonly I19ManualJournalService $manual) {}

    private function safe(callable $fn)
    {
        try { return $fn(); }
        catch (InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(),'ERP_V11_I19_INVALID',422); }
    }

    private function allowed(Request $r): array
    {
        $s=BackofficeOutletScope::resolve($r,FinanceOutletFilter::FILTER_ALL,false);
        $ids=array_values(array_filter(array_map('strval',$s['outlet_ids']??[])));
        $corp=(bool)$r->attributes->get('outlet_scope_can_adjust',false)&&!OutletScope::isLocked($r);
        return [$ids,$corp];
    }

    private function guard(Request $r,string $company,?string $outlet=null):void
    {
        [$ids]=$this->allowed($r);
        if (!in_array($company,['BKJB','MDMF','APB'],true)) throw new InvalidArgumentException('PT tidak dikenal.');
        if ($outlet) {
            if (!in_array($outlet,$ids,true)) throw new InvalidArgumentException('Outlet di luar scope Finance.');
            if (!DB::table('finance_outlet_company_mappings')->where('outlet_id',$outlet)->where('company_code',$company)->where('is_active',true)->exists()) {
                throw new InvalidArgumentException('Mapping outlet tidak cocok dengan PT.');
            }
            return;
        }
        // S03: a PT-level manual draft/template uses the EXISTING GP route
        // action permission. No additional corporate toggle is required.
        // Outlet-specific requests above remain assignment/mapping scoped.
        // A viewer still cannot create a draft or mutate a template: those
        // endpoints independently require CREATE/UPDATE in Sanctum/Spatie.
    }

    private function guardCompany(Request $r,string $company):void
    {
        // GET only: portal Finance VIEW may inspect all PT. Mutations call guard().
        if (!in_array($company,['BKJB','MDMF','APB'],true))
            throw new InvalidArgumentException('PT tidak dikenal.');
    }

    public function options(Request $r)
    {
        $company=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB']])['company_code'];
        return $this->safe(function()use($r,$company){
            $this->guardCompany($r,$company);
            $this->manual->ready();
            $accounts=DB::table('finance_v11_company_coas')->where('company_code',$company)
                ->where('is_active',true)->where('is_postable',true)->where('is_header',false)
                ->orderBy('code')->get(['id','code','name','account_type','normal_balance']);
            return ApiResponse::ok(['accounts'=>$accounts,
                'business_date'=>now('Asia/Jakarta')->toDateString(),
                'purposes'=>['MANUAL','TAX','OPERATIONAL'],
                'tax_types'=>['PPN_MASUKAN','PPN_KELUARAN','PPH_POTONG','PPH_SETOR','PENYESUAIAN'],
                'automations'=>[
                'depreciation'=>['enabled'=>false,'description'=>'Placeholder: belum ada engine depresiasi atau auto-post.'],
                'recurring'=>['enabled'=>false,'description'=>'Placeholder: belum ada scheduler atau auto-post.'],
            ]]);
        });
    }

    public function templates(Request $r)
    {
        $company=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB']])['company_code'];
        return $this->safe(function()use($r,$company){$this->guardCompany($r,$company);return ApiResponse::ok(['items'=>$this->manual->listTemplates($company)]);});
    }

    private function templateData(Request $r,bool $edit=false):array
    {
        $d=$r->validate([
            'company_code'=>['required','in:BKJB,MDMF,APB'],
            'code'=>['required','string','min:3','max:50'],
            'name'=>['required','string','max:160'],
            'description'=>['nullable','string','max:500'],
            'scope_type'=>['required','in:BOTH,OUTLET,CHAMBER'],
            'default_marking'=>['required','in:MARKING,UNMARKING'],
            'is_active'=>['nullable','boolean'],
            'expected_hash'=>$edit?['required','string','size:64']:['nullable','string','size:64'],
            'lines'=>['required','array','min:2','max:40'],
            'lines.*.v11_coa_id'=>['required','string','size:26'],
            'lines.*.side'=>['required','in:DEBIT,CREDIT'],
            'lines.*.percent'=>['required'],
            'lines.*.memo'=>['nullable','string','max:2000'],
        ]);
        return $d;
    }

    public function saveTemplate(Request $r,?string $id=null)
    {
        $d=$this->templateData($r,$id!==null);
        return $this->safe(function()use($r,$d,$id){
            $this->guard($r,$d['company_code']); // Template is PT-wide; only corporate scope may mutate it.
            return ApiResponse::ok($this->manual->saveTemplate($d['company_code'],$d,$r->user()?->id,$id),'Template CoA per PT tersimpan.');
        });
    }

    public function deactivate(Request $r,string $id)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],'expected_hash'=>['required','string','size:64']]);
        return $this->safe(function()use($r,$d,$id){
            $this->guard($r,$d['company_code']);
            return ApiResponse::ok($this->manual->deactivate($d['company_code'],$id,$d['expected_hash'],$r->user()?->id),'Template nonaktif; jurnal terdahulu tidak berubah.');
        });
    }

    private function entryData(Request $r,bool $stage=false):array
    {
        return $r->validate([
            'company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['nullable','string','size:26','exists:outlets,id'],
            'entry_mode'=>['required','in:MANUAL,TEMPLATE'],
            'client_request_id'=>['required','string','min:8','max:60','regex:/^[a-zA-Z0-9_-]+$/'],
            'business_date'=>['required','date_format:Y-m-d'],
            'journal_date'=>['nullable','date_format:Y-m-d'],
            'marking'=>['required','in:MARKING,UNMARKING'],
            'posting_purpose'=>['nullable','in:MANUAL,TAX,OPERATIONAL'],
            'tax_type'=>['nullable','in:PPN_MASUKAN,PPN_KELUARAN,PPH_POTONG,PPH_SETOR,PENYESUAIAN'],
            'tax_period'=>['nullable','date_format:Y-m'],
            'tax_coa_id'=>['nullable','string','size:26'],
            'document_checked'=>['nullable','boolean'],
            'description'=>['required','string','min:5','max:5000'],
            'reference_no'=>['nullable','string','max:120'],
            'lines'=>['required_if:entry_mode,MANUAL','array','min:2','max:100'],
            'lines.*.v11_coa_id'=>['required','string','size:26'],
            'lines.*.debit'=>['required','numeric','min:0'],
            'lines.*.credit'=>['required','numeric','min:0'],
            'lines.*.description'=>['nullable','string','max:2000'],
            'template_id'=>['required_if:entry_mode,TEMPLATE','nullable','string','size:26'],
            'template_hash'=>['required_if:entry_mode,TEMPLATE','nullable','string','size:64'],
            'amount'=>['required_if:entry_mode,TEMPLATE'],
            'preview_token'=>$stage?['required','string','size:64']:['nullable','string','size:64'],
        ]);
    }

    public function preview(Request $r)
    {
        $d=$this->entryData($r);
        return $this->safe(function()use($r,$d){$this->guard($r,$d['company_code'],$d['outlet_id']??null);return ApiResponse::ok($this->manual->preview($d,(string)$r->user()->id));});
    }

    public function stage(Request $r)
    {
        $d=$this->entryData($r,true);
        return $this->safe(function()use($r,$d){$this->guard($r,$d['company_code'],$d['outlet_id']??null);return ApiResponse::ok($this->manual->stage($d,(string)$r->user()->id),'Draft manual masuk General Posting.',201);});
    }

    public function history(Request $r)
    {
        $company=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB']])['company_code'];
        return $this->safe(function()use($r,$company){
            $this->guardCompany($r,$company);
            $ids=DB::table('finance_outlet_company_mappings')->where('company_code',$company)
                ->where('is_active',true)->pluck('outlet_id')->map(fn($v)=>(string)$v)->all();
            return ApiResponse::ok(['items'=>$this->manual->listEvents($company,$ids,true)]);
        });
    }
}
