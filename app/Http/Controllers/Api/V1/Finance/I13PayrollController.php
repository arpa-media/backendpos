<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpV11\I13PayrollAccrualService;
use App\Services\HumanResource\HrPayrollRecipientV13I10Service;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class I13PayrollController extends Controller
{
    public function __construct(private readonly I13PayrollAccrualService $service,private readonly HrPayrollRecipientV13I10Service $recipients) {}

    private function scope(Request $r):array
    {
        $s=BackofficeOutletScope::resolve($r,FinanceOutletFilter::FILTER_ALL,false);
        $ids=array_values(array_filter(array_map('strval',$s['outlet_ids']??[])));
        $corp=(bool)$r->attributes->get('outlet_scope_can_adjust',false)&&!OutletScope::isLocked($r);
        return [$ids,$corp];
    }
    private function assertScope(Request $r,string $id):void
    {
        $row=DB::table('finance_payroll_posting_inbox')->where('id',$id)->first(['outlet_id','company_code','source_system']);
        if(!$row||$row->source_system!=='HR_BACKOFFICE')throw new InvalidArgumentException('Pengajuan HR tidak tersedia.');
        [$ids,$corporate]=$this->scope($r);
        if($row->outlet_id){
            if(!in_array((string)$row->outlet_id,$ids,true))throw new InvalidArgumentException('Pengajuan bukan outlet yang diizinkan.');
        }elseif(!$corporate)throw new InvalidArgumentException('Pengajuan corporate memerlukan scope Finance corporate.');
    }
    private function assertReadable(string $id):void
    {
        // F09: finance.payroll_posting.view can review every PT, including corporate
        // and historical outlets. Mutations still go through assertScope/assertCompany.
        if(!DB::table('finance_payroll_posting_inbox')->where('id',$id)->where('source_system','HR_BACKOFFICE')->exists())
            throw new InvalidArgumentException('Pengajuan HR tidak tersedia.');
    }
    private function assertCompany(Request $r,string $company,?string $outlet):void
    {
        [$ids,$corp]=$this->scope($r);
        if($outlet){
            if(!in_array($outlet,$ids,true))throw new InvalidArgumentException('Outlet bukan scope user.');
            if(!DB::table('finance_outlet_company_mappings')->where('outlet_id',$outlet)->where('company_code',$company)->where('is_active',true)->exists())
                throw new InvalidArgumentException('Outlet tidak memiliki mapping PT yang aktif.');
        }elseif(!$corp)throw new InvalidArgumentException('Scope PT corporate tidak diizinkan.');
    }
    private function safe(callable $cb)
    {
        try{return ApiResponse::ok($cb());}
        catch(InvalidArgumentException $e){return ApiResponse::error($e->getMessage(),'ERP_V11_I13_VALIDATION',422);}
    }
    public function inbox(Request $r)
    {
        $d=$r->validate(['company_code'=>['nullable','in:BKJB,MDMF,APB'],'outlet_id'=>['nullable','string','size:26'],
            'request_type'=>['nullable',Rule::in(['PAYROLL','BONUS'])],'q'=>['nullable','string','max:120'],
            'status'=>['nullable','string','max:35'],'page'=>['nullable','integer','min:1'],'per_page'=>['nullable','integer','min:10','max:60']]);
        return $this->safe(fn()=> $this->service->list([],true,$d,true));
    }
    public function options(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],'outlet_id'=>['nullable','string','size:26']]);
        return $this->safe(fn()=> $this->service->options($d['company_code'],$d['outlet_id']??null));
    }
    public function preview(Request $r,string $id){return $this->safe(function()use($id){$this->assertReadable($id);return $this->service->preview($id);});}
    public function recipients(Request $r,string $id)
    {
        return $this->safe(function()use($id){$this->assertReadable($id);
            $rows=$this->recipients->snapshots($id);return ['items'=>array_map(fn($s)=>[
                'name'=>$s['full_name'],'nisj'=>$s['nisj'],'email'=>$s['email'],'bank_name'=>$s['bank_name'],
                'bank_account'=>$s['bank_account'],'net_hr'=>$s['net_amount']],$rows)];
        });
    }
    public function accrual(Request $r,string $id)
    {
        return $this->safe(function()use($r,$id){$this->assertScope($r,$id);return $this->service->stageAccrual($id,$r->user()?->id);});
    }
    public function payment(Request $r,string $id)
    {
        $d=$r->validate(['amount'=>['required','numeric','min:0.01'],'payment_date'=>['required','date_format:Y-m-d'],
            'idempotency_key'=>['required','string','min:12','max:150'],'bank_reference'=>['required','string','min:5','max:160'],
            'transfer_confirmed'=>['required','accepted']]);
        return $this->safe(function()use($r,$id,$d){$this->assertScope($r,$id);return $this->service->stagePayment($id,$d,$r->user()?->id);});
    }
    public function payments(Request $r,string $id){return $this->safe(function()use($id){$this->assertReadable($id);return $this->service->payments($id);});}
    public function map(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],'outlet_id'=>['nullable','string','size:26'],
            'role'=>['required',Rule::in(I13PayrollAccrualService::ROLES)],'v11_coa_id'=>['required','string','size:26']]);
        return $this->safe(function()use($r,$d){$this->assertCompany($r,$d['company_code'],$d['outlet_id']??null);
            return $this->service->upsertMap($d,$r->user()?->id);});
    }
}
