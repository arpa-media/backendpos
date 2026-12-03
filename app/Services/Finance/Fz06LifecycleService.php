<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Services\ErpV11\I10GeneralPostingBridgeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * FZ06: Post-free commercial lifecycle projection.
 * Physical stock is owned by the Warehouse/Outlet engines; no second stock posting.
 * APB and buyer PT GP drafts are on POST HOLD until paired PT writer signoff.
 * Purchasing invoice and Cash/Bank Treasury are owned by their existing bridges.
 */
final class Fz06LifecycleService
{
    private const LINKS = 'finance_fz06_lifecycle_links';

    public function __construct(
        private readonly I10GeneralPostingBridgeService $i10,
        private readonly FinanceF11StockShoppingService $f11,
    ) {}

    public function assertReady(): void
    {
        foreach ([self::LINKS, 'finance_fz05_purchasing_po_links', 'finance_v11_i15_account_maps',
            'finance_v11_i15_events', 'finance_v11_i16_events', 'pur_purchase_orders',
            'pur_invoices', 'pur_invoice_payments', 'finance_treasury_transactions',
            'wh_v3_delivery_orders', 'wh_v3_goods_receipts', 'wh_v3_outgoing_invoices',
            'wh_ledger_postings', 'wh_ledger_entries', 'stk_inventory_movements',
            'finance_outlet_company_mappings', 'finance_purchasing_auto_events',
            'fnb_os_purchase_orders', 'fnb_os_goods_receipts', 'wh_v3_goods_receipt_items',
            'wh_v3_outgoing_invoice_items', 'finance_general_postings'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('FZ06 skema wajib belum lengkap: '.$table);
        }
    }

    public function cutoff(): string
    {
        $value = trim((string)config('finance_fz06.cutover_at', ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2})?$/D', $value)) {
            throw new InvalidArgumentException('FZ06 cutover belum dikonfigurasi. Set ERP_FZ06_CUTOVER_AT secara eksplisit sesudah UAT.');
        }
        return strlen($value) === 10 ? $value.' 00:00:00' : $value;
    }

    private function assertNew(string $createdAt): void
    {
        if ($createdAt < $this->cutoff()) {
            throw new InvalidArgumentException('FZ06 hanya untuk event setelah cutover; histori lama tidak di-backfill otomatis.');
        }
    }

    /** Read-only preview for one Stock Request; --apply delegates to source-specific staging. */
    public function stock(string $requestId, bool $apply = false): array
    {
        $this->assertReady();
        $r = DB::table('stk_requests')->where('id', $requestId)->first();
        if (!$r || (string)$r->request_channel !== 'warehouse_operations') {
            throw new InvalidArgumentException('Bukan Stock Request Housemade canonical.');
        }
        $pos = DB::table('pur_purchase_orders')->where('stock_request_id', $requestId)
            ->where('source_type','STOCK_INVENTORY_REQUEST')->where('status','APPROVED')->get(['id']);
        if ($pos->count() !== 1) throw new InvalidArgumentException('Canonical Stock PO approved tidak tunggal.');
        $poId = (string)$pos->first()->id;
        if (!DB::table('finance_fz05_purchasing_po_links')->where('source_type','STOCK_REQUEST')
            ->where('po_id',$poId)->where('request_id',$requestId)->exists()) {
            throw new InvalidArgumentException('Bukti lineage FZ05 PR/PO belum tersedia; FZ06 tidak dapat meneruskan.');
        }
        $deliveries = DB::table('wh_v3_delivery_orders')->where('source_type','stock_request')
            ->where('source_id',$requestId)->where('destination_type','outlet')
            ->where('destination_id',$r->outlet_id)->orderBy('id')->limit(60)->get();
        $out = [];
        foreach ($deliveries as $do) {
            $out[] = $this->stockDispatch($r,$poId,$do,$apply);
            $gr = DB::table('wh_v3_goods_receipts')->where('delivery_order_id',$do->id)->first();
            if (!$gr || (string)$gr->status !== 'completed') continue;
            $out[] = $this->buyerGr($r,$poId,$do,$gr,$apply);
            $out[] = $this->sellerAr($r,$poId,$do,$gr,$apply);
            $out[] = $this->sellerCogs($r,$poId,$do,$gr,$apply);
            $out = array_merge($out,$this->stockPayments($r,$poId,$gr,$apply));
        }
        return ['source'=>'STOCK_REQUEST','request_id'=>$requestId,'po_id'=>$poId,
            'mode'=>$apply?'DRAFT_ONLY':'READ_ONLY','stages'=>$out,'gl_posted'=>false];
    }

    private function stockDispatch(object $r,string $poId,object $do,bool $apply): array
    {
        $stage = 'DISPATCH_TRANSIT';
        try {
            $this->assertNew((string)$do->created_at);
            if (!in_array((string)$do->status,['dispatched','receiving','completed'],true)) throw new InvalidArgumentException('DO belum dispatch.');
            $date = substr((string)$do->dispatched_at,0,10);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)) throw new InvalidArgumentException('Waktu dispatch tidak final.');
            $this->company((string)$do->warehouse_id,$date,'APB');
            $p = DB::table('wh_ledger_postings')->where('idempotency_key','WAREHOUSE-V7-DO-DISPATCH-OUT:'.(string)$do->id)
                ->where('warehouse_id',$do->warehouse_id)->where('status','posted')->first();
            if (!$p || !$p->posted_at) throw new InvalidArgumentException('Stok OUT Warehouse belum posted.');
            $entries = DB::table('wh_ledger_entries')->where('posting_id',$p->id)->where('direction','OUT')
                ->orderBy('id')->get(['id','sku_id','quantity_base','total_cost']);
            if ($entries->isEmpty() || $entries->contains(fn($x)=>(float)$x->quantity_base<=0))
                throw new InvalidArgumentException('Rincian valuasi dispatch tidak lengkap.');
            $amount = $this->money((string)DB::table('wh_ledger_entries')->where('posting_id',$p->id)
                ->where('direction','OUT')->sum('total_cost'));
            $snap = ['do_id'=>$do->id,'dispatch_posting_id'=>$p->id,'posted_at'=>$p->posted_at,
                'lines'=>$entries->map(fn($x)=>[$x->id,$x->sku_id,(string)$x->quantity_base,(string)$x->total_cost])->all()];
            return $this->journal('STOCK_REQUEST',$stage,(string)$do->id,(string)$r->id,$poId,'APB',null,
                $amount,$date,(string)$do->delivery_number,$snap,'TRANSIT','INVENTORY',$apply);
        } catch (Throwable $e) {return $this->held($stage,(string)$do->id,$e);}
    }

    private function buyerGr(object $r,string $poId,object $do,object $gr,bool $apply): array
    {
        $stage='BUYER_GR_ACCRUAL';
        try {
            $this->assertNew((string)$gr->created_at);
            $ctx=$this->stockInvoice($r,$do,$gr);
            $this->company((string)$r->outlet_id,$ctx['date'],$ctx['buyer']);
            $posted = DB::table('stk_inventory_movements')->where('movement_type','goods_receipt')
                ->where('reference_type','wh_v3_goods_receipt')->where('reference_id',$gr->id)
                ->where('outlet_id',$r->outlet_id)->where('quantity','>',0)->count();
            if (!$gr->outlet_inventory_posted_at || $posted < 1) {
                throw new InvalidArgumentException('Stok outlet belum masuk ledger secara sah.');
            }
            $snap=$ctx['finger']+['received_movement_count'=>$posted,'outlet_inventory_posted_at'=>$gr->outlet_inventory_posted_at];
            return $this->journal('STOCK_REQUEST',$stage,(string)$gr->id,(string)$r->id,$poId,
                $ctx['buyer'],(string)$r->outlet_id,$ctx['gross'],$ctx['date'],(string)$ctx['mirror']->invoice_number,
                $snap,'INVENTORY','INTERCOMPANY_AP',$apply);
        } catch (Throwable $e) {return $this->held($stage,(string)$gr->id,$e);}
    }

    private function sellerAr(object $r,string $poId,object $do,object $gr,bool $apply): array
    {
        $stage='APB_RECEIVABLE';
        try {
            $this->assertNew((string)$gr->created_at);
            $ctx=$this->stockInvoice($r,$do,$gr);
            $this->company((string)$do->warehouse_id,$ctx['date'],'APB');
            return $this->journal('STOCK_REQUEST',$stage,(string)$ctx['invoice']->id,(string)$r->id,$poId,
                'APB',null,$ctx['gross'],$ctx['date'],(string)$ctx['invoice']->invoice_number,
                $ctx['finger'],'INTERCOMPANY_AR','INTERCOMPANY_SALES',$apply);
        } catch (Throwable $e) {return $this->held($stage,(string)$gr->id,$e);}
    }

    private function sellerCogs(object $r,string $poId,object $do,object $gr,bool $apply): array
    {
        $stage='APB_COGS';
        try {
            $this->assertNew((string)$gr->created_at);
            $ctx=$this->stockInvoice($r,$do,$gr);
            $this->company((string)$do->warehouse_id,$ctx['date'],'APB');
            $short=DB::table('wh_v3_goods_receipt_items')->where('goods_receipt_id',$gr->id)
                ->where('not_received_qty_base','>',0)->exists();
            if ($short) throw new InvalidArgumentException('GR partial/short; biaya dispatch belum dapat seluruhnya diakui sebagai HPP.');
            $dispatch=DB::table('wh_ledger_postings')->where('idempotency_key','WAREHOUSE-V7-DO-DISPATCH-OUT:'.$do->id)
                ->where('status','posted')->first();
            if (!$dispatch) throw new InvalidArgumentException('Ledger dispatch APB tidak ada.');
            $cost=$this->money((string)DB::table('wh_ledger_entries')->where('posting_id',$dispatch->id)->sum('total_cost'));
            if ($cost !== $ctx['cost']) throw new InvalidArgumentException('Valuasi HPP invoice tidak sama dengan ledger dispatch.');
            return $this->journal('STOCK_REQUEST',$stage,(string)$ctx['invoice']->id,(string)$r->id,$poId,
                'APB',null,$cost,$ctx['date'],(string)$ctx['invoice']->invoice_number,
                $ctx['finger']+['dispatch_ledger_id'=>$dispatch->id,'cost'=>$cost],
                'INTERCOMPANY_COGS','TRANSIT',$apply);
        } catch (Throwable $e) {return $this->held($stage,(string)$gr->id,$e);}
    }

    private function stockInvoice(object $r,object $do,object $gr): array
    {
        if ($gr->status!=='completed' || !$gr->completed_at || !$gr->outgoing_invoice_id) {
            throw new InvalidArgumentException('GR Warehouse belum completed bersama invoice.');
        }
        $invoice=DB::table('wh_v3_outgoing_invoices')->where('id',$gr->outgoing_invoice_id)
            ->where('goods_receipt_id',$gr->id)->where('source_type','stock_request')
            ->where('source_id',$r->id)->where('destination_type','outlet')
            ->where('destination_id',$r->outlet_id)->first();
        if (!$invoice || (string)$invoice->currency_code!=='IDR'
            || (string)$invoice->warehouse_id!==(string)$do->warehouse_id) {
            throw new InvalidArgumentException('Invoice APB tidak konsisten dengan GR/DO dan PT buyer.');
        }
        $mirror=DB::table('pur_invoices')->where('direction','INCOMING')
            ->where('source_document_kind','WAREHOUSE_OUTGOING_INVOICE')
            ->where('source_document_id',$invoice->id)->whereNull('deleted_at')->first();
        if (!$mirror || !in_array((string)$mirror->status,['ISSUED','PARTIALLY_PAID','PAID'],true)) {
            throw new InvalidArgumentException('Incoming Invoice Purchasing belum issued.');
        }
        if ((string)$mirror->outlet_id!==(string)$r->outlet_id || (string)$mirror->currency!=='IDR'
            || (string)$mirror->journal_status==='POSTED') {
            throw new InvalidArgumentException('Incoming Invoice sudah memiliki legacy GL, atau scope PT/outlet berbeda.');
        }
        $gross=$this->money((string)$invoice->grand_total);
        if ($gross!==$this->money((string)$mirror->total_amount)) throw new InvalidArgumentException('Incoming Invoice dan invoice Warehouse berbeda nominal.');
        $lines=DB::table('wh_v3_outgoing_invoice_items')->where('outgoing_invoice_id',$invoice->id)
            ->get(['line_total','inventory_cost_total']);
        if ($lines->isEmpty() || $gross!==$this->money((string)$lines->sum('line_total'))
            || $this->money((string)$invoice->stock_valuation_total)
                !==$this->money((string)$lines->sum('inventory_cost_total'))) {
            throw new InvalidArgumentException('Detail biaya dan harga invoice tidak balance dengan header.');
        }
        $date=(string)($gr->receipt_date ?: substr((string)$gr->completed_at,0,10));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)) throw new InvalidArgumentException('Business date GR tidak valid.');
        $buyer=$this->company((string)$r->outlet_id,$date);
        if (!in_array($buyer,['BKJB','MDMF'],true)) throw new InvalidArgumentException('Buyer harus BKJB/MDMF.');
        $received=DB::table('wh_v3_goods_receipt_items')->where('goods_receipt_id',$gr->id)
            ->orderBy('id')->get(['id','received_qty_base','not_received_qty_base']);
        if ($received->isEmpty()) throw new InvalidArgumentException('GR tidak memiliki detail kuantitas.');
        $finger=['gr_id'=>$gr->id,'do_id'=>$do->id,'completed_at'=>$gr->completed_at,
            'invoice_id'=>$invoice->id,'invoice_number'=>$invoice->invoice_number,
            'mirror_id'=>$mirror->id,'mirror_number'=>$mirror->invoice_number,'gross'=>$gross,
            'cost'=>(string)$invoice->stock_valuation_total,
            'received'=>$received->map(fn($x)=>[$x->id,(string)$x->received_qty_base,(string)$x->not_received_qty_base])->all()];
        return ['invoice'=>$invoice,'mirror'=>$mirror,'gross'=>$gross,
            'cost'=>$this->money((string)$invoice->stock_valuation_total),'buyer'=>$buyer,'date'=>$date,'finger'=>$finger];
    }

    /** Existing Purchasing invoice payment already owns its Cash/Bank Treasury draft. Never second-journal it. */
    private function stockPayments(object $r,string $poId,object $gr,bool $apply): array
    {
        $out=[];
        $invoice=DB::table('pur_invoices')->where('source_document_kind','WAREHOUSE_OUTGOING_INVOICE')
            ->where('source_document_id',$gr->outgoing_invoice_id)->where('direction','INCOMING')->whereNull('deleted_at')->first();
        if (!$invoice) return $out;
        $payments=DB::table('pur_invoice_payments')->where('invoice_id',$invoice->id)
            ->where('status','POSTED')->orderBy('id')->limit(80)->get();
        foreach ($payments as $p) {
            $stage='BUYER_PAYMENT_TREASURY';
            try {
                $this->assertNew((string)$p->created_at);
                $t=DB::table('finance_treasury_transactions')->where('source_key','ERP-I03:INVOICE-PAYMENT:'.$p->id)->first();
                $buyer=$this->company((string)$r->outlet_id,(string)$p->payment_date);
                if (!$t || (string)$t->id !== (string)$p->treasury_transaction_id
                    || !in_array((string)$t->transaction_type,['bank_out','cash_out'],true)
                    || (string)$t->company_code!==$buyer
                    || substr((string)$t->transaction_date,0,10)!==(string)$p->payment_date
                    || $this->money((string)$p->amount)!==$this->money((string)$t->amount)) {
                    throw new InvalidArgumentException('Payment Purchasing belum terhubung Cash/Bank draft yang valid.');
                }
                $status=$t->general_posting_id?'TREASURY_GP_LINKED':'CASH_BANK_DRAFT';
                $snap=['payment_id'=>$p->id,'invoice_id'=>$invoice->id,'treasury_id'=>$t->id,
                    'amount'=>(string)$p->amount,'payment_date'=>$p->payment_date,'status'=>$t->status];
                $out[]=$this->linkExisting('STOCK_REQUEST',$stage,(string)$p->id,(string)$r->id,$poId,
                    (string)$t->company_code,(string)$r->outlet_id,$this->money((string)$p->amount),
                    $snap,(string)$t->id,$t->general_posting_id?$t->general_posting_id:null,$status,$apply);
            } catch (Throwable $e) {$out[]=$this->held($stage,(string)$p->id,$e);}
        }
        return $out;
    }

    public function shopping(string $poId,bool $apply=false): array
    {
        $this->assertReady();
        $po=DB::table('fnb_os_purchase_orders')->where('id',$poId)->first();
        if (!$po) throw new InvalidArgumentException('Outlet Shopping PO tidak ditemukan.');
        $source=DB::table('finance_fz05_purchasing_po_links')->where('source_type','OUTLET_SHOPPING')
            ->where('po_id',$poId)->first();
        if (!$source) throw new InvalidArgumentException('FZ05 approved source link belum tersedia.');
        $out=[];
        $gr=DB::table('fnb_os_goods_receipts')->where('po_id',$poId)->first();
        if ($gr && $gr->status==='completed') {
            try {
                $this->assertNew((string)$gr->created_at);
                $old=DB::table('finance_v11_i16_events')->where('stage','GR_ACCRUAL')->where('reference_id',$gr->id)->first();
                if ($old) {
                    $out[]=['stage'=>'GR_ACCRUAL','reference_id'=>$gr->id,'status'=>$old->status,
                        'general_posting_id'=>$old->general_posting_id,'idempotent'=>true];
                } elseif (!$apply) {
                    try {
                        $p=$this->f11->previewAccrual((string)$gr->id);
                        $out[]=['stage'=>'GR_ACCRUAL','reference_id'=>$gr->id,'status'=>'READY_DRAFT',
                            'amount'=>$p['source']['amount'],'general_posting_id'=>null];
                    } catch (Throwable $e) {$out[]=$this->held('GR_ACCRUAL',(string)$gr->id,$e);}
                } else {
                    // F11 verifies real released stock movements, nota SHA, CoA V11 and exact plan SHA.
                    // Variance requires independent approval and is deliberately not auto-staged.
                    $p=$this->f11->previewAccrual((string)$gr->id);
                    $result=$this->f11->stageAccrual((string)$gr->id,'',
                        (string)$p['source_sha256'],(string)$p['plan_sha256'],null);
                    $out[]=['stage'=>'GR_ACCRUAL','reference_id'=>$gr->id,'status'=>$result['status'],
                        'general_posting_id'=>$result['general_posting_id']??null,'gl_posted'=>false];
                }
            } catch (Throwable $e) {$out[]=$this->held('GR_ACCRUAL',(string)$gr->id,$e);}
        }
        // The old settlement engine requires legacy POSTED GL. Do not synthesize paid/payment
        // rows or a second bank journal before a certified native AP payment cutover.
        $out[]=['stage'=>'PAYMENT','reference_id'=>$poId,'status'=>'PAYMENT_GATED',
            'reason_code'=>'WAIT_NATIVE_AP_AND_BANK_PROOF','general_posting_id'=>null,'gl_posted'=>false];
        return ['source'=>'OUTLET_SHOPPING','po_id'=>$poId,'mode'=>$apply?'DRAFT_ONLY':'READ_ONLY',
            'stages'=>$out,'gl_posted'=>false];
    }

    /** Mapping is V11 per PT and effective date; no default legacy account. */
    private function mapped(string $company,?string $outlet,string $role): string
    {
        $rows=DB::table('finance_v11_i15_account_maps')->where('company_code',$company)
            ->where('role',$role)->where('treasury_key','')->where('is_active',true)
            ->where(fn($q)=>$q->whereNull('outlet_id')->when($outlet,fn($q)=>$q->orWhere('outlet_id',$outlet)))
            ->get(['v11_coa_id','outlet_id']);
        $specific=$outlet?$rows->filter(fn($x)=>(string)$x->outlet_id===$outlet)->values():collect();
        $effective=$specific->isNotEmpty()?$specific:$rows->filter(fn($x)=>$x->outlet_id===null)->values();
        if ($effective->count()!==1) throw new InvalidArgumentException('Mapping '.$role.' belum tunggal/aktif.');
        return (string)$effective->first()->v11_coa_id;
    }

    private function company(string $outlet,string $date,?string $expected=null):string
    {
        $list=DB::table('finance_outlet_company_mappings')->where('outlet_id',$outlet)
            ->where('is_active',true)
            ->where(fn($q)=>$q->whereNull('effective_from')->orWhere('effective_from','<=',$date))
            ->where(fn($q)=>$q->whereNull('effective_to')->orWhere('effective_to','>=',$date))
            ->pluck('company_code')->map(fn($v)=>strtoupper((string)$v))->unique();
        if ($list->count()!==1 || ($expected && $list->first()!==$expected)) {
            throw new InvalidArgumentException('Mapping PT outlet/warehouse pada tanggal sumber tidak sah.');
        }
        return (string)$list->first();
    }

    private function money(string $raw):string
    {
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$raw) || (float)$raw<=0) {
            throw new InvalidArgumentException('Nominal sumber harus positif dengan dua desimal.');
        }
        return number_format((float)$raw,2,'.','');
    }

    private function journal(string $type,string $stage,string $ref,string $request,string $po,
        string $company,?string $outlet,string $amount,string $date,string $number,
        array $snapshot,string $drRole,string $crRole,bool $apply): array
    {
        $finger=hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        $base=['stage'=>$stage,'reference_id'=>$ref,'company_code'=>$company,'amount'=>$amount,
            'source_fingerprint'=>$finger,'gl_posted'=>false];
        $old=DB::table(self::LINKS)->where('source_type',$type)->where('stage',$stage)->where('reference_id',$ref)->first();
        if ($old && $old->general_posting_id) {
            if (!hash_equals((string)$old->source_fingerprint,$finger)) {
                return $base+['status'=>'RECONCILE_SOURCE','general_posting_id'=>$old->general_posting_id];
            }
            return $base+['status'=>'SKIP_IDENTICAL','general_posting_id'=>$old->general_posting_id];
        }
        if (!$apply) return $base+['status'=>'READY_FOR_MAPPING','general_posting_id'=>null];
        try {
            return DB::transaction(function()use($type,$stage,$ref,$request,$po,$company,$outlet,$amount,$date,$number,
                $snapshot,$drRole,$crRole,$finger,$base):array{
                $link=DB::table(self::LINKS)->where('source_type',$type)->where('stage',$stage)
                    ->where('reference_id',$ref)->lockForUpdate()->first();
                if ($link && $link->general_posting_id) {
                    if (!hash_equals((string)$link->source_fingerprint,$finger)) {
                        throw new InvalidArgumentException('FZ06: source berubah setelah GP DRAFT.');
                    }
                    return $base+['status'=>'SKIP_IDENTICAL','general_posting_id'=>$link->general_posting_id];
                }
                $id=(string)($link?->id??Str::ulid());
                $row=['source_type'=>$type,'stage'=>$stage,'reference_id'=>$ref,'request_id'=>$request,
                    'po_id'=>$po,'company_code'=>$company,'outlet_id'=>$outlet,'amount'=>$amount,
                    'source_fingerprint'=>$finger,'status'=>'PENDING_MAPPING','reason_code'=>'AWAIT_V11_COA',
                    'updated_at'=>now()];
                if (!$link) DB::table(self::LINKS)->insert($row+['id'=>$id,'created_at'=>now()]);
                else DB::table(self::LINKS)->where('id',$id)->update($row);
                if ($stage==='BUYER_GR_ACCRUAL') {
                    if (DB::table('finance_purchasing_auto_events')->where('event_key','STOCK_REQUEST_GR:'.$ref)
                        ->where('status','POSTED')->exists()
                        || DB::table('finance_general_postings')->where('source_key','FIN-PUR-STOCK-GR:'.$ref)->exists()) {
                        throw new InvalidArgumentException('Terdapat posting legacy untuk GR. Tidak membuat draft duplikat.');
                    }
                }
                $legacyStage=$stage==='BUYER_GR_ACCRUAL'?'BUYER_RECEIPT':$stage;
                if (DB::table('finance_v11_i15_events')->where('stage',$legacyStage)->where('reference_id',
                    $stage==='BUYER_GR_ACCRUAL'?(string)($snapshot['invoice_id']??''):$ref)->exists()) {
                    throw new InvalidArgumentException('Event I15 sudah ada. Rekonsiliasi sebelum FZ06.');
                }
                $dr=$this->mapped($company,$outlet,$drRole);$cr=$this->mapped($company,$outlet,$crRole);
                if ($dr===$cr) throw new InvalidArgumentException('Akun debit/kredit tidak boleh sama.');
                $lines=[
                    ['v11_coa_id'=>$dr,'debit'=>$amount,'credit'=>'0.00','description'=>$stage.' · Debit'],
                    ['v11_coa_id'=>$cr,'debit'=>'0.00','credit'=>$amount,'description'=>$stage.' · Kredit'],
                ];
                $gp=$this->i10->stage(['company_code'=>$company,'outlet_id'=>$outlet,
                    'source_module'=>'PERSEDIAAN','source_identity'=>'ERP_FZ06:'.$stage.':'.$ref,
                    'business_date'=>$date,'journal_date'=>$date,'marking'=>'UNMARKING',
                    'reference_no'=>$number,'description'=>'FZ06 · '.$stage.' · '.$number.' (HOLD PT cutover)',
                    'lines'=>$lines],null);
                if (($gp['status']??'')!=='DRAFT'||empty($gp['general_posting_id'])) {
                    throw new InvalidArgumentException('I10 tidak membentuk GP DRAFT yang seimbang.');
                }
                DB::table(self::LINKS)->where('id',$id)->update([
                    'status'=>'DRAFT_HOLD','reason_code'=>'AWAIT_PAIRED_PT_CERTIFICATION',
                    'mapping_fingerprint'=>hash('sha256',json_encode($lines,JSON_THROW_ON_ERROR)),
                    'general_posting_id'=>$gp['general_posting_id'],'updated_at'=>now(),
                ]);
                return $base+['status'=>'DRAFT_HOLD','general_posting_id'=>$gp['general_posting_id']];
            },3);
        } catch (Throwable $e) {
            // A mapping conflict never authorizes falling back to legacy CoA or GL POST.
            return $base+['status'=>'PENDING_MAPPING_OR_REVIEW','general_posting_id'=>null,
                'reason_code'=>class_basename($e)];
        }
    }

    private function linkExisting(string $type,string $stage,string $ref,string $request,string $po,
        string $company,string $outlet,string $amount,array $snapshot,string $treasury,
        ?string $gp,string $status,bool $apply):array
    {
        $finger=hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR));
        $base=['stage'=>$stage,'reference_id'=>$ref,'status'=>$status,
            'general_posting_id'=>$gp,'treasury_transaction_id'=>$treasury,'amount'=>$amount,'gl_posted'=>false];
        if (!$apply) return $base;
        return DB::transaction(function()use($type,$stage,$ref,$request,$po,$company,$outlet,$amount,$snapshot,
            $treasury,$gp,$status,$finger,$base):array{
            $old=DB::table(self::LINKS)->where('source_type',$type)->where('stage',$stage)
                ->where('reference_id',$ref)->lockForUpdate()->first();
            if ($old && !hash_equals((string)$old->source_fingerprint,$finger)
                && $old->general_posting_id) throw new InvalidArgumentException('Cash/Bank source berubah setelah linked GP.');
            $payload=['request_id'=>$request,'po_id'=>$po,'company_code'=>$company,'outlet_id'=>$outlet,
                'amount'=>$amount,'status'=>$status,'reason_code'=>'EXISTING_TREASURY_SINGLE_WRITER',
                'source_fingerprint'=>$finger,'treasury_transaction_id'=>$treasury,
                'general_posting_id'=>$gp,'updated_at'=>now()];
            if ($old) DB::table(self::LINKS)->where('id',$old->id)->update($payload);
            else DB::table(self::LINKS)->insert($payload+['id'=>(string)Str::ulid(),
                'source_type'=>$type,'stage'=>$stage,'reference_id'=>$ref,'created_at'=>now()]);
            return $base;
        },3);
    }

    private function held(string $stage,string $ref,Throwable $e):array
    {
        return ['stage'=>$stage,'reference_id'=>$ref,'status'=>'PENDING_REVIEW',
            'reason_code'=>class_basename($e),'general_posting_id'=>null,'gl_posted'=>false];
    }
}
