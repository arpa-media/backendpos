<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpV11\I15StockRequestIntercompanyService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class I15StockRequestPostingController extends Controller
{
    public function __construct(private readonly I15StockRequestIntercompanyService $svc) {}

    private function safe(callable $fn)
    {
        try{return ApiResponse::ok($fn());}
        catch(InvalidArgumentException $e){return ApiResponse::error($e->getMessage(),'ERP_V11_I15_VALIDATION',422);}
    }
    private function access(Request $r):array
    {
        $s=BackofficeOutletScope::resolve($r,FinanceOutletFilter::FILTER_ALL,false);
        return [array_values(array_filter(array_map('strval',$s['outlet_ids']??[]))),
            (bool)$r->attributes->get('outlet_scope_can_adjust',false)&&!OutletScope::isLocked($r)];
    }
    private function assertSource(Request $r,array $s):void
    {
        [$ids,$corporate]=$this->access($r);
        $outlet=$s['outlet_id']?:($s['warehouse_id']??null);
        if($outlet && in_array((string)$outlet,$ids,true))return;
        if(!$corporate)abort(403,'PT/outlet Stock Request di luar Access Matrix pengguna.');
    }
    private function assertMap(Request $r,string $company,?string $outlet):void
    {
        [$ids,$corporate]=$this->access($r);
        if($outlet && in_array($outlet,$ids,true))return;
        if(!$corporate)abort(403,'Mapping CoA tidak dapat diubah pada PT/outlet ini.');
    }
    public function list(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB']]);
        return $this->safe(function()use($r,$d){[$outlets,$corp]=$this->access($r);
            return $this->svc->listing($d['company_code'],$outlets,$corp);});
    }
    public function documents(Request $r,string $id)
    {
        return $this->safe(function()use($r,$id){
            $request=DB::table('stk_requests')->where('id',$id)->first(['id','request_number','outlet_id']);
            if(!$request)abort(404,'Stock Request tidak tersedia.');
            [$outlets,$corp]=$this->access($r);
            if(!$corp&&!in_array((string)$request->outlet_id,$outlets,true)
                &&!DB::table('wh_v3_delivery_orders')->where('source_type','stock_request')
                    ->where('source_id',$id)->whereIn('warehouse_id',$outlets)->exists())
                abort(403,'Stock Request di luar scope.');
            // ERP-FZ05:I15-SOURCE-EVENTS — canonical SPV-approved Stock PR/PO is visible too.
            $po=DB::table('pur_purchase_orders')->where('stock_request_id',$id)->whereIn('source_type',['warehouse','STOCK_INVENTORY_REQUEST'])
                ->orderByDesc('created_at')->limit(30)->get(['id','po_number','status','total_amount']);
            $do=DB::table('wh_v3_delivery_orders')->where('source_type','stock_request')->where('source_id',$id)
                ->orderByDesc('created_at')->limit(40)->get(['id','delivery_number','status','dispatched_at']);
            $gr=DB::table('wh_v3_goods_receipts as g')->join('wh_v3_delivery_orders as d','d.id','=','g.delivery_order_id')
                ->where('d.source_type','stock_request')->where('d.source_id',$id)->limit(40)
                ->get(['g.id','g.goods_receipt_number','g.status','g.outgoing_invoice_id']);
            $inv=DB::table('wh_v3_outgoing_invoices')->where('source_type','stock_request')->where('source_id',$id)
                ->limit(40)->get(['id','invoice_number','status','grand_total','stock_valuation_total']);
            $payments=DB::table('wh_v3_invoice_payments')->where('document_source','auto_outgoing')
                ->whereIn('document_id',$inv->pluck('id')->all())->limit(100)
                ->get(['id','document_id','payment_number','amount','payment_date','status']);
            $events=DB::table('finance_v11_i15_events')->where('request_id',$id)->orderBy('created_at')
                ->get(['id','stage','reference_id','company_code','status','amount','general_posting_id']);
            // FZ05 accrual DRAFT/hold is projected alongside I15 events, without writing GL.
            if (\Illuminate\Support\Facades\Schema::hasTable('finance_fz05_purchasing_po_links')) {
                $fz05=DB::table('finance_fz05_purchasing_po_links as l')
                    ->leftJoin('finance_general_postings as gp','gp.id','=','l.general_posting_id')
                    ->where('l.request_id',$id)->where('l.source_type','STOCK_REQUEST')
                    ->get(['l.id','l.po_id','l.company_code','l.status','l.amount',
                        'l.general_posting_id','gp.status as gp_status']);
                $events=$events->concat($fz05->map(static fn($e)=>(object)[
                    'id'=>$e->id,'stage'=>'PO_ACCRUAL','reference_id'=>$e->po_id,
                    'company_code'=>$e->company_code,'status'=>$e->general_posting_id
                        ? ($e->gp_status==='DRAFT'?'DRAFT':'RECONCILE_GP') : $e->status,
                    'amount'=>$e->amount,'general_posting_id'=>$e->general_posting_id,
                ]));
            }
            // ERP-FZ06:I15-LIFECYCLE-PROJECTION — read-only source evidence, no GL writer.
            if (\Illuminate\Support\Facades\Schema::hasTable('finance_fz06_lifecycle_links')) {
                $fz06=DB::table('finance_fz06_lifecycle_links as l')
                    ->leftJoin('finance_general_postings as gp','gp.id','=','l.general_posting_id')
                    ->where('l.request_id',$id)->where('l.source_type','STOCK_REQUEST')
                    ->orderBy('l.created_at')->limit(100)->get([
                        'l.id','l.stage','l.reference_id','l.company_code','l.status','l.amount',
                        'l.general_posting_id','gp.status as gp_status']);
                $events=$events->concat($fz06->map(static fn($e)=>(object)[
                    'id'=>$e->id,'stage'=>$e->stage,'reference_id'=>$e->reference_id,
                    'company_code'=>$e->company_code,'status'=>$e->general_posting_id
                        ? ($e->gp_status==='DRAFT'?'DRAFT':($e->gp_status??'RECONCILE_GP')) : $e->status,
                    'amount'=>$e->amount,'general_posting_id'=>$e->general_posting_id,
                ]));
            }
            $purchasingInvoices=DB::table('pur_invoices')->where('direction','INCOMING')
                ->where('source_document_kind','WAREHOUSE_OUTGOING_INVOICE')
                ->whereIn('source_document_id',$inv->pluck('id')->all())->whereNull('deleted_at')
                ->limit(60)->get(['id','invoice_number','status','total_amount','paid_amount',
                    'balance_due','source_document_id']);
            $cashBankPayments=DB::table('pur_invoice_payments as p')
                ->leftJoin('finance_treasury_transactions as t','t.id','=','p.treasury_transaction_id')
                ->whereIn('p.invoice_id',$purchasingInvoices->pluck('id')->all())
                ->orderBy('p.payment_date')->limit(100)->get([
                    'p.id','p.payment_number','p.payment_date','p.amount','p.status',
                    'p.treasury_transaction_id','t.treasury_number','t.status as treasury_status',
                    't.general_posting_id']);
            return ['request'=>(array)$request,'purchase_orders'=>$po,'delivery_orders'=>$do,
                'goods_receipts'=>$gr,'invoices'=>$inv,'payments'=>$payments,
                'purchasing_invoices'=>$purchasingInvoices,'cash_bank_payments'=>$cashBankPayments,
                'events'=>$events];
        });
    }
    public function maps(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['nullable','string','size:26']]);
        $this->assertMap($r,$d['company_code'],$d['outlet_id']??null);
        return $this->safe(fn()=>$this->svc->options($d['company_code'],$d['outlet_id']??null));
    }
    public function saveMap(Request $r)
    {
        $d=$r->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['nullable','string','size:26'],
            'role'=>['required',Rule::in(I15StockRequestIntercompanyService::ROLES)],
            'treasury_key'=>['nullable','string','max:80'],
            'v11_coa_id'=>['required','string','size:26']]);
        $this->assertMap($r,$d['company_code'],$d['outlet_id']??null);
        return $this->safe(fn()=>$this->svc->saveMap($d,$r->user()?->id));
    }
    public function preview(Request $r)
    {
        $d=$r->validate(['stage'=>['required',Rule::in(I15StockRequestIntercompanyService::STAGES)],
            'reference_id'=>['required','string','max:80'],
            'cost_amount'=>['nullable','string','max:30'],
            'cost_evidence_ref'=>['nullable','string','max:300'],
            'buyer_bank_reference'=>['nullable','string','max:160']]);
        return $this->safe(function()use($r,$d){$p=$this->svc->preview($d['stage'],$d['reference_id'],$d);
            $this->assertSource($r,$p['source']);return $p;});
    }
    public function stage(Request $r)
    {
        // F11: cross-PT source lifecycle is not PT-writer certified (APB gate).
        // Stop the I10 legacy bridge lane until symmetric APB/buyer journals exist.
        return ApiResponse::error('Posting Stock Request antar-PT menunggu sertifikasi jurnal APB dan PT pembeli. Tidak membuat draft legacy.', 'F11_INTERCOMPANY_CUTOVER_LOCKED', 409);
    }
}
