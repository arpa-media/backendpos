<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpV11\I16OutletShoppingPostingService as Engine;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class I16OutletShoppingPostingController extends Controller
{
    public function __construct(private readonly Engine $svc) {}
    private function result(callable $handler)
    {
        try{return ApiResponse::ok($handler());}
        catch(InvalidArgumentException $e){return ApiResponse::error($e->getMessage(),'ERP_V11_I16_VALIDATION',422);}
    }
    private function access(Request $r):array
    {
        $scope=BackofficeOutletScope::resolve($r,FinanceOutletFilter::FILTER_ALL,false);
        $ids=array_values(array_map('strval',$scope['outlet_ids']??[]));
        $corporate=(bool)$r->attributes->get('outlet_scope_can_adjust',false)&&!OutletScope::isLocked($r);
        return [$ids,$corporate];
    }
    private function assertOutlet(Request $r,string $outlet):void
    {
        [$ids,$corporate]=$this->access($r);
        if(!$corporate&&!in_array($outlet,$ids,true))abort(403,'Outlet di luar Access Matrix Finance.');
    }
    private function sourceOutlet(array $d):string
    {
        $stage=$d['stage'];$ref=$d['reference_id'];
        $poId=$stage==='PO_COMMITMENT'?$ref:($stage==='GR_ACCRUAL'?
            (string)DB::table('fnb_os_goods_receipts')->where('id',$ref)->value('po_id'):(string)($d['po_id']??''));
        $outlet=(string)DB::table('fnb_os_purchase_orders')->where('id',$poId)->value('outlet_id');
        if($outlet==='')abort(404,'Dokumen Outlet Shopping tidak ditemukan.');
        return $outlet;
    }
    public function list(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF']]);
        return $this->result(function()use($r,$d){[$ids,$corporate]=$this->access($r);
            return $this->svc->listing($d['company_code'],$ids,$corporate);});
    }
    public function documents(Request $r,string $poId)
    {
        return $this->result(function()use($r,$poId){
            $po=DB::table('fnb_os_purchase_orders')->where('id',$poId)->first();
            if(!$po)abort(404,'PO tidak ditemukan.');$this->assertOutlet($r,(string)$po->outlet_id);
            $gr=DB::table('fnb_os_goods_receipts')->where('po_id',$poId)->first();
            // ERP-FZ05:I16-REQUEST-DOC — PR number and PO status from authorized source.
            $request=DB::table('fnb_os_requests')->where('id',$po->request_id)
                ->where('outlet_id',$po->outlet_id)->first(['id','request_number','status']);
            $events=DB::table('finance_v11_i16_events')->where('po_id',$poId)
                ->orderBy('created_at')->get(['id','stage','status','amount','inventory_amount',
                    'variance_amount','business_date','general_posting_id','reference_id','created_at']);
            if (\Illuminate\Support\Facades\Schema::hasTable('finance_fz05_purchasing_po_links')
                && !$events->contains(static fn($e)=>$e->stage==='PO_COMMITMENT')) {
                $link=DB::table('finance_fz05_purchasing_po_links')->where('source_type','OUTLET_SHOPPING')
                    ->where('po_id',$poId)->first(['id','po_id','amount']);
                if ($link) $events->push((object)['id'=>$link->id,'stage'=>'PO_COMMITMENT',
                    'status'=>'COMMITMENT','amount'=>$link->amount,'general_posting_id'=>null,
                    'reference_id'=>$link->po_id,'created_at'=>null]);
            }
            return ['po'=>(array)$po,'request'=>$request?(array)$request:null,'gr'=>$gr?(array)$gr:null,
                'invoices'=>DB::table('fnb_os_po_invoices')->where('po_id',$poId)
                    ->get(['id','original_name','sha256','uploaded_at']),
                'events'=>$events,
                'legacy_po'=>DB::table('fnb_os_po_finance_outbox')->where('po_id',$poId)
                    ->first(['status','finance_journal_id']),
                'legacy_payments'=>DB::table('fnb_os_finance_payments')->where('po_id',$poId)
                    ->get(['status','amount_idr','payment_reference'])];
        });
    }
    public function maps(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF'],
            'outlet_id'=>['required','string','size:26']]);
        $this->assertOutlet($r,$d['outlet_id']);
        return $this->result(fn()=>$this->svc->maps($d['company_code'],$d['outlet_id']));
    }
    public function saveMap(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF'],
            'outlet_id'=>['required','string','size:26'],
            'role'=>['required',Rule::in(Engine::ROLES)],
            'treasury_key'=>['nullable','string','max:80'],
            'v11_coa_id'=>['required','string','size:26']]);
        $this->assertOutlet($r,$d['outlet_id']);
        return $this->result(fn()=>$this->svc->saveMap($d,$r->user()?->id));
    }
    private function validated(Request $r,bool $staging):array
    {
        $d=$r->validate(['stage'=>['required',Rule::in(Engine::STAGES)],
            'reference_id'=>['required','string','max:80'],
            'po_id'=>['nullable','string','max:36'],
            'amount'=>['nullable','string','max:30'],
            'payment_date'=>['nullable','date_format:Y-m-d'],
            'bank_key'=>['nullable','string','max:80'],
            'bank_reference'=>['nullable','string','max:160'],
            'variance_evidence_ref'=>['nullable','string','max:300'],
            'reason'=>[$staging?'required':'nullable','string','min:10','max:1000'],
            'confirm_documents'=>[$staging?'required':'nullable','accepted'],
            'confirm_no_legacy'=>[$staging?'required':'nullable','accepted'],
            'proof'=>[$staging&&$r->input('stage')==='PAYMENT'?'required':'nullable',
                'file','mimes:pdf,jpg,jpeg,png','max:5120']]);
        $this->assertOutlet($r,$this->sourceOutlet($d));
        return $d;
    }
    public function preview(Request $r)
    {
        $d=$this->validated($r,false);
        return $this->result(fn()=>$this->svc->preview($d['stage'],$d['reference_id'],$d));
    }
    public function stage(Request $r)
    {
        // F11: forbid the old I10 legacy draft lane. Native GR accrual has a
        // separate source/plan SHA guarded endpoint. Payment waits for PT POST.
        return ApiResponse::error('Draft Outlet Shopping lama dikunci. Gunakan F11 untuk GR Accrual V11.', 'F11_OUTLET_LEGACY_DRAFT_LOCKED', 409);
    }
    public function proof(Request $r,string $eventId)
    {
        $e=DB::table('finance_v11_i16_events')->where('id',$eventId)->first();
        if(!$e||$e->stage!=='PAYMENT'||!$e->proof_storage_path)abort(404);
        $this->assertOutlet($r,(string)$e->outlet_id);
        if(!Storage::disk('local')->exists($e->proof_storage_path))abort(404);
        return Storage::disk('local')->download($e->proof_storage_path,'bukti-transfer-'.$eventId);
    }
}
