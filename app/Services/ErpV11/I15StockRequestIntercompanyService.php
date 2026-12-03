<?php

namespace App\Services\ErpV11;

use App\Services\Finance\FinanceGeneralPostingService;
use App\Support\Finance\FinanceScopeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * I15: safe two-company Stock Request lifecycle. Only I10 writes GL, always DRAFT.
 * Inventory movements remain owned by the Warehouse engine; no stock quantities are changed here.
 */
final class I15StockRequestIntercompanyService
{
    private const EVENTS='finance_v11_i15_events';
    private const MAP='finance_v11_i15_account_maps';
    public const STAGES=['PO_COMMITMENT','DISPATCH_TRANSIT','BUYER_RECEIPT','APB_RECEIVABLE','APB_COGS','BUYER_PAYMENT','APB_PAYMENT_RECEIVED'];
    public const ROLES=['INVENTORY','TRANSIT','INTERCOMPANY_AP','INTERCOMPANY_AR','INTERCOMPANY_SALES','INTERCOMPANY_COGS','BANK'];

    public function __construct(
        private readonly I10GeneralPostingBridgeService $bridge,
        private readonly FinanceGeneralPostingService $general,
        private readonly FinanceScopeResolver $scope,
    ) {}

    public static function cents(mixed $value,bool $allowZero=false):int
    {
        $v=trim((string)$value);
        if(!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$v))throw new InvalidArgumentException('Nominal harus angka positif dengan maksimal dua desimal.');
        [$n,$dec]=array_pad(explode('.',$v,2),2,'');
        $c=(int)$n*100+(int)str_pad($dec,2,'0');
        if(!$allowZero&&$c<=0)throw new InvalidArgumentException('Nominal harus lebih dari nol.');
        return $c;
    }
    public static function money(int $c):string {return number_format($c/100,2,'.','');}

    public function assertReady():void
    {
        $this->bridge->assertReady();
        foreach ([self::EVENTS,self::MAP,'stk_requests','pur_purchase_orders','wh_v3_delivery_orders',
            'wh_v3_delivery_order_items','wh_v3_goods_receipts','wh_v3_goods_receipt_items',
            'wh_v3_outgoing_invoices','wh_v3_outgoing_invoice_items','wh_v3_invoice_payments',
            'finance_purchasing_auto_events','finance_outlet_company_mappings'] as $table)
            if(!Schema::hasTable($table))throw new InvalidArgumentException("I15: tabel {$table} belum tersedia. Periksa migrasi I08–I15.");
    }

    private function request(string $id):object
    {
        $r=DB::table('stk_requests')->where('id',$id)->first();
        if(!$r)throw new InvalidArgumentException('Stock Request tidak ditemukan.');
        $buyer=$this->scope->resolve(null,(string)$r->outlet_id);
        // Never silently use today's company for a document from a different effective mapping.
        $validAtDate=DB::table('finance_outlet_company_mappings')->where('outlet_id',$r->outlet_id)
            ->where('company_code',$buyer['company_code'])->where('is_active',true)
            ->where(fn($q)=>$q->whereNull('effective_from')->orWhere('effective_from','<=',$r->request_date))
            ->where(fn($q)=>$q->whereNull('effective_to')->orWhere('effective_to','>=',$r->request_date))->exists();
        if(!$validAtDate)throw new InvalidArgumentException('Mapping PT pada tanggal Stock Request berbeda/tidak tersedia; audit histori outlet.');
        if(!in_array($buyer['company_code'],['BKJB','MDMF'],true))
            throw new InvalidArgumentException('I15 hanya untuk Stock Request milik BKJB/MDMF dari APB.');
        return $r;
    }

    private function verifiedWarehouse(object $d):void
    {
        $scope=$this->scope->resolve(null,(string)$d->warehouse_id);
        if($scope['company_code']!=='APB')throw new InvalidArgumentException('Warehouse source harus dipetakan ke PT APB.');
    }

    private function purchaseOrder(string $id):array
    {
        $po=DB::table('pur_purchase_orders')->where('id',$id)->first();
        if(!$po||strtolower((string)$po->source_type)!=='warehouse'||!in_array(strtolower((string)$po->status),['approved','issued','completed','fulfilled','partially_fulfilled'],true))
            throw new InvalidArgumentException('PO warehouse belum disetujui atau bukan Stock Request warehouse.');
        $r=$this->request((string)$po->stock_request_id);
        if((string)$po->outlet_id!==(string)$r->outlet_id)throw new InvalidArgumentException('PO tidak sesuai outlet request.');
        return [$po,$r];
    }

    private function delivery(string $id):array
    {
        $d=DB::table('wh_v3_delivery_orders')->where('id',$id)->first();
        if(!$d||$d->source_type!=='stock_request'||$d->destination_type!=='outlet'
            ||!in_array(strtolower((string)$d->status),['dispatched','receiving','completed'],true)||!$d->dispatched_at)
            throw new InvalidArgumentException('Delivery Order Stock Request belum dispatch.');
        $this->verifiedWarehouse($d);
        $r=$this->request((string)$d->source_id);
        if((string)$d->destination_id!==(string)$r->outlet_id)throw new InvalidArgumentException('Tujuan DO tidak sesuai outlet request.');
        if(!DB::table('pur_purchase_orders')->where('stock_request_id',$r->id)->where('source_type','warehouse')
            ->whereIn('status',['approved','issued','completed','fulfilled','partially_fulfilled'])->exists())
            throw new InvalidArgumentException('PO warehouse dari Stock Request belum tersedia.');
        $lines=DB::table('wh_v3_delivery_order_items')->where('delivery_order_id',$id)->orderBy('id')
            ->get(['id','sku_id','sent_qty_base']);
        if(!$lines->count()||$lines->contains(fn($l)=>(float)$l->sent_qty_base<=0))
            throw new InvalidArgumentException('Delivery Order tidak memiliki seluruh kuantitas kirim yang valid.');
        return [$d,$r,$lines];
    }

    private function invoice(string $id):array
    {
        $inv=DB::table('wh_v3_outgoing_invoices')->where('id',$id)->first();
        if(!$inv||$inv->source_type!=='stock_request'||$inv->destination_type!=='outlet'
            ||!in_array(strtolower((string)$inv->status),['approved','issued','partially_paid','paid'],true)
            ||(string)$inv->currency_code!=='IDR')throw new InvalidArgumentException('Invoice Housemaid belum issued/approved dalam IDR.');
        $gr=DB::table('wh_v3_goods_receipts')->where('id',$inv->goods_receipt_id)->first();
        if(!$gr||strtolower((string)$gr->status)!=='completed'||!$gr->completed_at
            ||(string)$gr->outgoing_invoice_id!==(string)$inv->id)throw new InvalidArgumentException('GR belum completed atau invoice belum terhubung secara sah.');
        [$d,$r,$doLines]=$this->delivery((string)$gr->delivery_order_id);
        if((string)$inv->warehouse_id!==(string)$d->warehouse_id||(string)$inv->destination_id!==(string)$r->outlet_id
            ||(string)$inv->source_id!==(string)$r->id||(string)$gr->destination_id!==(string)$r->outlet_id)
            throw new InvalidArgumentException('Relasi Invoice–GR–DO–Stock Request tidak konsisten.');
        $items=DB::table('wh_v3_outgoing_invoice_items')->where('outgoing_invoice_id',$id)->get(['line_total','inventory_cost_total']);
        if(!$items->count())throw new InvalidArgumentException('Invoice tidak memiliki detail.');
        $amount=self::cents((string)$inv->grand_total);$sum=0;$cost=0;
        foreach($items as $item){$sum+=self::cents((string)$item->line_total,true);$cost+=self::cents((string)$item->inventory_cost_total,true);}
        if($sum!==$amount||$cost!==self::cents((string)$inv->stock_valuation_total,true))
            throw new InvalidArgumentException('Nilai item invoice tidak seimbang dengan total/valuasi stok.');
        $this->legacyGuard((string)$gr->id,(string)$inv->id);
        return [$inv,$gr,$d,$r,$amount,$cost];
    }

    private function legacyGuard(string $grId,string $invoiceId):void
    {
        if(DB::table('finance_purchasing_auto_events')->where('event_key','STOCK_REQUEST_GR:'.$grId)
            ->whereIn('status',['POSTED','DRAFT'])->exists()
            ||DB::table('finance_general_postings')->where('source_key','FIN-PUR-STOCK-GR:'.$grId)
                ->whereIn('status',['POSTED','DRAFT'])->exists())
            throw new InvalidArgumentException('GR sudah memiliki jurnal Finance Purchasing legacy. Lakukan rekonsiliasi/reversal sebelum I15.');
        if(Schema::hasTable('pur_invoices')&&DB::table('pur_invoices')
            ->where('direction','INCOMING')->where('source_document_kind','WAREHOUSE_OUTGOING_INVOICE')
            ->where('source_document_id',$invoiceId)->whereNull('deleted_at')
            ->where('journal_status','POSTED')->exists())
            throw new InvalidArgumentException('Incoming Invoice legacy sudah POSTED; jangan buat hutang ganda.');
    }

    private function payment(string $id):array
    {
        $p=DB::table('wh_v3_invoice_payments')->where('id',$id)->first();
        if(!$p||$p->document_source!=='auto_outgoing'||$p->direction!=='outgoing'||$p->status!=='posted'
            ||!$p->confirmed_at||!$p->reference_number||!$p->payment_account_id)
            throw new InvalidArgumentException('Pembayaran invoice APB belum dikonfirmasi dan memiliki referensi bank.');
        [$inv,$gr,$d,$r,$amount,$cost]=$this->invoice((string)$p->document_id);
        if((string)$p->warehouse_id!==(string)$inv->warehouse_id)
            throw new InvalidArgumentException('Payment tidak sesuai invoice/warehouse APB.');
        if(self::cents((string)$p->amount)>$amount)throw new InvalidArgumentException('Payment melebihi invoice.');
        return [$p,$inv,$gr,$d,$r,self::cents((string)$p->amount),$amount];
    }

    private function event(string $stage,string $referenceId):?object
    {
        return DB::table(self::EVENTS)->where('stage',$stage)->where('reference_id',$referenceId)->first();
    }
    private function requirePosted(string $stage,string $id):object
    {
        $e=$this->event($stage,$id);
        if(!$e||$e->status!=='POSTED'||!$e->general_posting_id)
            throw new InvalidArgumentException("Tahap {$stage} harus POSTED sebelum tahap ini.");
        return $e;
    }

    /** Read source of truth anew at every POST. Input only supplies audited financial evidence not yet in Warehouse. */
    private function source(string $stage,string $id,array $evidence=[]):array
    {
        if(!in_array($stage,self::STAGES,true))throw new InvalidArgumentException('Tahap I15 tidak valid.');
        if($stage==='PO_COMMITMENT') {
            [$po,$r]=$this->purchaseOrder($id);
            $amount=self::cents((string)$po->total_amount);
            return ['stage'=>$stage,'reference_id'=>$id,'request_id'=>(string)$r->id,'company_code'=>$this->scope->resolve(null,$r->outlet_id)['company_code'],
                'outlet_id'=>(string)$r->outlet_id,'warehouse_id'=>null,'amount'=>self::money($amount),
                'business_date'=>(string)$r->request_date,'reference_no'=>(string)$po->po_number,
                'fingerprint_data'=>['po_id'=>$id,'request_id'=>$r->id,'amount'=>self::money($amount)],'non_ledger'=>true];
        }
        if($stage==='DISPATCH_TRANSIT') {
            [$d,$r,$items]=$this->delivery($id);
            $amount=self::cents((string)($evidence['cost_amount']??''));
            $costRef=trim((string)($evidence['cost_evidence_ref']??''));
            if(mb_strlen($costRef)<12)throw new InvalidArgumentException('Referensi bukti valuasi yang disahkan Finance wajib minimal 12 karakter.');
            $inv=DB::table('wh_v3_outgoing_invoices')->where('goods_receipt_id',function($q)use($id){$q->select('id')->from('wh_v3_goods_receipts')->where('delivery_order_id',$id)->limit(1);})->first();
            if($inv && $amount!==self::cents((string)$inv->stock_valuation_total,true))
                throw new InvalidArgumentException('Valuasi dispatch tidak sama dengan stock valuation invoice.');
            $finger=['do_id'=>$id,'request_id'=>$r->id,'dispatched_at'=>(string)$d->dispatched_at,
                'items'=>$items->map(fn($l)=>[$l->id,$l->sku_id,(string)$l->sent_qty_base])->all(),
                'cost_amount'=>self::money($amount),'cost_evidence_ref'=>$costRef];
            return ['stage'=>$stage,'reference_id'=>$id,'request_id'=>(string)$r->id,'company_code'=>'APB',
                'outlet_id'=>null,'warehouse_id'=>(string)$d->warehouse_id,'amount'=>self::money($amount),
                'business_date'=>CarbonImmutable::parse($d->dispatched_at)->timezone('Asia/Makassar')->toDateString(),
                'reference_no'=>(string)$d->delivery_number,'fingerprint_data'=>$finger];
        }
        if(in_array($stage,['BUYER_RECEIPT','APB_RECEIVABLE','APB_COGS'],true)) {
            [$inv,$gr,$d,$r,$gross,$cost]=$this->invoice($id);
            $company=$stage==='BUYER_RECEIPT'?$this->scope->resolve(null,$r->outlet_id)['company_code']:'APB';
            if($stage==='APB_COGS'){
                $short=DB::table('wh_v3_goods_receipt_items')->where('goods_receipt_id',$gr->id)
                    ->where('not_received_qty_base','>',0)->exists();
                if($short)throw new InvalidArgumentException('APB COGS tidak boleh memakai seluruh stok dispatch ketika GR partial/shortage. Harus ada cost allocation/variance yang disetujui.');
            }
            $amount=$stage==='APB_COGS'?$cost:$gross;
            if($amount<=0)throw new InvalidArgumentException('Tidak ada nominal invoice/cost yang valid.');
            $data=['invoice_id'=>$id,'goods_receipt_id'=>$gr->id,'do_id'=>$d->id,'request_id'=>$r->id,
                'invoice_total'=>self::money($gross),'inventory_cost'=>self::money($cost),
                'completed_at'=>(string)$gr->completed_at,'invoice_number'=>(string)$inv->invoice_number];
            return ['stage'=>$stage,'reference_id'=>$id,'request_id'=>(string)$r->id,'company_code'=>$company,
                'outlet_id'=>$stage==='BUYER_RECEIPT'?(string)$r->outlet_id:null,'warehouse_id'=>(string)$d->warehouse_id,
                'amount'=>self::money($amount),'business_date'=>$stage==='BUYER_RECEIPT'?(string)($gr->receipt_date?:substr((string)$gr->completed_at,0,10)):(string)$inv->invoice_date,
                'reference_no'=>(string)$inv->invoice_number,'fingerprint_data'=>$data];
        }
        [$p,$inv,$gr,$d,$r,$paid,$gross]=$this->payment($id);
        $buyer=$stage==='BUYER_PAYMENT';
        $bankRef=$buyer?trim((string)($evidence['buyer_bank_reference']??'')):(string)$p->reference_number;
        if(mb_strlen($bankRef)<6)throw new InvalidArgumentException('Referensi mutasi bank yang dapat diaudit wajib diisi.');
        $data=['payment_id'=>$id,'invoice_id'=>$inv->id,'request_id'=>$r->id,'amount'=>self::money($paid),
            'payment_date'=>(string)$p->payment_date,'apb_payment_reference'=>(string)$p->reference_number,
            'buyer_bank_reference'=>$buyer?$bankRef:null,'warehouse_payment_account_id'=>(string)$p->payment_account_id];
        return ['stage'=>$stage,'reference_id'=>$id,'request_id'=>(string)$r->id,
            'company_code'=>$buyer?$this->scope->resolve(null,$r->outlet_id)['company_code']:'APB',
            'outlet_id'=>$buyer?(string)$r->outlet_id:null,'warehouse_id'=>(string)$d->warehouse_id,
            'amount'=>self::money($paid),'business_date'=>(string)$p->payment_date,
            'reference_no'=>(string)$p->payment_number,'fingerprint_data'=>$data,
            'treasury_key'=>$buyer?'':(string)$p->payment_account_id];
    }

    private function fingerprint(array $s):string
    {
        return hash('sha256',json_encode($s['fingerprint_data'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    }

    private function map(string $company,?string $outlet,string $role,string $treasury=''):string
    {
        $q=DB::table(self::MAP)->where('company_code',$company)->where('role',$role)->where('treasury_key',$treasury)->where('is_active',true)
            ->where(fn($b)=>$b->whereNull('outlet_id')->when($outlet,fn($x)=>$x->orWhere('outlet_id',$outlet)))
            ->orderByRaw('CASE WHEN outlet_id IS NULL THEN 1 ELSE 0 END');
        $row=$q->first();
        if(!$row)throw new InvalidArgumentException("Mapping CoA {$company}/{$role} belum aktif.");
        return (string)$row->v11_coa_id;
    }

    private function lines(array $s):array
    {
        $amount=(string)$s['amount'];$company=$s['company_code'];$outlet=$s['outlet_id'];
        $pair=match($s['stage']) {
            'DISPATCH_TRANSIT'=>['TRANSIT','INVENTORY'],
            'BUYER_RECEIPT'=>['INVENTORY','INTERCOMPANY_AP'],
            'APB_RECEIVABLE'=>['INTERCOMPANY_AR','INTERCOMPANY_SALES'],
            'APB_COGS'=>['INTERCOMPANY_COGS','TRANSIT'],
            'BUYER_PAYMENT'=>['INTERCOMPANY_AP','BANK'],
            'APB_PAYMENT_RECEIVED'=>['BANK','INTERCOMPANY_AR'],
            default=>throw new InvalidArgumentException('PO komitmen tidak memiliki jurnal ledger.'),
        };
        $treasury=($s['stage']==='APB_PAYMENT_RECEIVED')?(string)($s['treasury_key']??''):'';
        $debit=$this->map($company,$outlet,$pair[0],$pair[0]==='BANK'?$treasury:'');
        $credit=$this->map($company,$outlet,$pair[1],$pair[1]==='BANK'?$treasury:'');
        if($debit===$credit)throw new InvalidArgumentException('CoA debit dan kredit harus berbeda.');
        return [
            ['v11_coa_id'=>$debit,'debit'=>$amount,'credit'=>'0.00','description'=>$s['stage'].' · Debit'],
            ['v11_coa_id'=>$credit,'debit'=>'0.00','credit'=>$amount,'description'=>$s['stage'].' · Kredit'],
        ];
    }

    private function prerequisites(array $s):void
    {
        $stage=$s['stage'];$id=$s['reference_id'];
        if($stage==='BUYER_RECEIPT'||$stage==='APB_RECEIVABLE'||$stage==='APB_COGS') {
            $inv=DB::table('wh_v3_outgoing_invoices')->where('id',$id)->first();
            $gr=DB::table('wh_v3_goods_receipts')->where('id',$inv->goods_receipt_id)->first();
            $dispatch=$this->requirePosted('DISPATCH_TRANSIT',(string)$gr->delivery_order_id);
            if($stage==='APB_RECEIVABLE')$this->requirePosted('BUYER_RECEIPT',$id);
            if($stage==='APB_COGS'){
                $this->requirePosted('APB_RECEIVABLE',$id);
                if(self::cents((string)$dispatch->amount)!==self::cents((string)$inv->stock_valuation_total,true))
                    throw new InvalidArgumentException('COGS APB berbeda dari transit dispatch. Koreksi melalui adjustment dengan persetujuan Finance.');
            }
        }
        if($stage==='BUYER_PAYMENT'||$stage==='APB_PAYMENT_RECEIVED') {
            $p=DB::table('wh_v3_invoice_payments')->where('id',$id)->first();
            $this->requirePosted('BUYER_RECEIPT',(string)$p->document_id);
            if($stage==='APB_PAYMENT_RECEIVED'){
                $this->requirePosted('APB_RECEIVABLE',(string)$p->document_id);
                $this->requirePosted('BUYER_PAYMENT',$id);
            }
            $invoice=DB::table('wh_v3_outgoing_invoices')->where('id',$p->document_id)->first();
            $buyer=$stage==='BUYER_PAYMENT';
            $sum=0;
            $events=DB::table(self::EVENTS)->where('stage',$stage)
                ->whereIn('status',['DRAFT','POSTED'])->where('reference_id','!=',$id)
                ->where('invoice_id',$invoice->id)->get(['amount']);
            foreach($events as $event)$sum+=self::cents((string)$event->amount);
            if($sum+self::cents((string)$s['amount'])>self::cents((string)$invoice->grand_total))
                throw new InvalidArgumentException('Total pembayaran jurnal termasuk draft melebihi nilai invoice.');
        }
    }

    public function options(string $company,?string $outlet):array
    {
        $this->assertReady();$this->scope->resolve($company,$outlet);
        return ['roles'=>self::ROLES,'accounts'=>$this->bridge->options($company)['accounts'],
            'mapping'=>DB::table(self::MAP)->where('company_code',$company)
                ->where(fn($q)=>$q->whereNull('outlet_id')->when($outlet,fn($q)=>$q->orWhere('outlet_id',$outlet)))
                ->orderBy('role')->limit(100)->get()->map(fn($r)=>(array)$r)->all()];
    }

    public function saveMap(array $data,?string $actor):array
    {
        $this->assertReady();$company=strtoupper($data['company_code']);$outlet=$data['outlet_id']??null;
        $this->scope->resolve($company,$outlet);
        $role=$data['role'];if(!in_array($role,self::ROLES,true))throw new InvalidArgumentException('Role mapping tidak sah.');
        $treasury=$role==='BANK'?(string)($data['treasury_key']??''):'';
        if($role==='BANK'&&$company==='APB'&&$treasury==='')throw new InvalidArgumentException('Rekening APB wajib memilih warehouse payment account ID.');
        if($role==='BANK'&&$company!=='APB'&&$treasury!=='')throw new InvalidArgumentException('BANK outlet menggunakan mapping default tanpa treasury key APB.');
        if($role!=='BANK'&&$treasury!=='')throw new InvalidArgumentException('Treasury key hanya berlaku untuk BANK.');
        $id=(string)$data['v11_coa_id'];
        $valid=$this->bridge->options($company)['accounts'];
        if(!$valid->contains(fn($v)=>(string)$v->id===$id))throw new InvalidArgumentException('CoA belum memiliki bridge aktif dan postable pada PT ini.');
        $key=hash('sha256',implode('|',[$company,$outlet?:'PT',$role,$treasury]));
        return DB::transaction(function()use($key,$company,$outlet,$role,$treasury,$id,$actor){
            $old=DB::table(self::MAP)->where('mapping_key',$key)->lockForUpdate()->first();
            if($old&&$old->v11_coa_id!==$id&&DB::table(self::EVENTS)->where('company_code',$company)
                ->whereIn('status',['DRAFT','POSTED'])->exists())
                throw new InvalidArgumentException('Mapping PT memiliki jurnal aktif. Revisi mapping memerlukan cutover/version baru.');
            DB::table(self::MAP)->updateOrInsert(['mapping_key'=>$key],['id'=>$old->id??(string)Str::ulid(),
                'company_code'=>$company,'outlet_id'=>$outlet,'role'=>$role,'treasury_key'=>$treasury,
                'v11_coa_id'=>$id,'is_active'=>true,'updated_by_user_id'=>$actor,'created_at'=>$old->created_at??now(),'updated_at'=>now()]);
            return ['mapping_key'=>$key,'company_code'=>$company,'role'=>$role,'v11_coa_id'=>$id];
        },3);
    }

    public function listing(string $company,array $outletIds,bool $corporate):array
    {
        $this->assertReady();
        $allowed=$corporate||count($outletIds)>0;
        if(!$allowed)return ['items'=>[]];
        $q=DB::table('stk_requests as r')->join('pur_purchase_orders as p','p.stock_request_id','=','r.id')
            ->join('finance_outlet_company_mappings as m','m.outlet_id','=','r.outlet_id')
            ->when($company==='APB',fn($q)=>$q->whereIn('m.company_code',['BKJB','MDMF']),
                fn($q)=>$q->where('m.company_code',$company))
            // ERP-FZ05:CANONICAL-STOCK-LIST — include SPV-approved Housemade canonical PO.
            ->where('m.is_active',true)->whereIn('p.source_type',['warehouse','STOCK_INVENTORY_REQUEST'])
            ->when(!$corporate && $company==='APB',fn($q)=>$q->whereExists(fn($sq)=>$sq
                ->selectRaw('1')->from('wh_v3_delivery_orders as d')
                ->whereColumn('d.source_id','r.id')->where('d.source_type','stock_request')
                ->whereIn('d.warehouse_id',$outletIds)))
            ->when(!$corporate && $company!=='APB',fn($q)=>$q->whereIn('r.outlet_id',$outletIds))
            ->orderByDesc('r.created_at')->limit(80)
            ->get(['r.id','r.request_number','r.outlet_id','r.request_date','r.status','p.id as po_id','p.po_number','p.status as po_status','p.total_amount']);
        return ['items'=>$q->map(fn($r)=>(array)$r)->all()];
    }

    public function preview(string $stage,string $id,array $evidence=[]):array
    {
        $this->assertReady();$s=$this->source($stage,$id,$evidence);
        $existing=$this->event($stage,$id);
        $result=['source'=>$s,'existing'=>$existing?(array)$existing:null,'ready'=>false,'lines'=>[],'blockers'=>[]];
        if($existing){$result['blockers'][]='Tahap sudah pernah dibuat ('.$existing->status.').';return $result;}
        try{
            if(!($s['non_ledger']??false)){
                $this->prerequisites($s);
                $lines=$this->lines($s);
                $this->bridge->prepare($s['company_code'],$s['outlet_id'],$lines);
                $result['lines']=$lines;
            }
            $result['ready']=true;
        }catch(InvalidArgumentException $e){$result['blockers'][]=$e->getMessage();}
        return $result;
    }

    public function stage(string $stage,string $id,array $evidence,?string $actor,string $reason):array
    {
        if(mb_strlen(trim($reason))<10)throw new InvalidArgumentException('Alasan verifikasi wajib minimal 10 karakter.');
        return DB::transaction(function()use($stage,$id,$evidence,$actor,$reason){
            $this->assertReady();
            if($this->event($stage,$id))throw new InvalidArgumentException('Tahap ini sudah tercatat, tidak boleh dibuat dua kali.');
            $s=$this->source($stage,$id,$evidence);
            $this->prerequisites($s);
            $preview=$this->preview($stage,$id,$evidence);
            if(!$preview['ready'])throw new InvalidArgumentException(implode(' | ',$preview['blockers']));
            $gp=null;
            if(!($s['non_ledger']??false)){
                $module=match($stage){
                    'APB_RECEIVABLE'=>'PENJUALAN',
                    'APB_COGS'=>'HPP',
                    'BUYER_PAYMENT','APB_PAYMENT_RECEIVED'=>'SETTLEMENT',
                    default=>'PERSEDIAAN',
                };
                $gp=$this->bridge->stage(['company_code'=>$s['company_code'],'outlet_id'=>$s['outlet_id'],
                    'lines'=>$preview['lines'],'source_module'=>$module,'source_identity'=>'I15:'.$stage.':'.$id,
                    'business_date'=>$s['business_date'],'marking'=>'UNMARKING',
                    'reference_no'=>$s['reference_no'],'description'=>'Intercompany Stock Request · '.$stage.' · '.$s['reference_no']],$actor);
            }
            $eid=(string)Str::ulid();
            DB::table(self::EVENTS)->insert(['id'=>$eid,'stage'=>$stage,'reference_id'=>$id,'request_id'=>$s['request_id'],
                'invoice_id'=>in_array($stage,['BUYER_RECEIPT','APB_RECEIVABLE','APB_COGS'],true)?$id:
                    (in_array($stage,['BUYER_PAYMENT','APB_PAYMENT_RECEIVED'],true)?DB::table('wh_v3_invoice_payments')->where('id',$id)->value('document_id'):null),
                'company_code'=>$s['company_code'],'outlet_id'=>$s['outlet_id'],'warehouse_id'=>$s['warehouse_id'],
                'status'=>($s['non_ledger']??false)?'COMMITMENT':'DRAFT',
                'amount'=>$s['amount'],'business_date'=>$s['business_date'],'source_fingerprint'=>$this->fingerprint($s),
                'source_snapshot'=>json_encode($s,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                'general_posting_id'=>$gp['general_posting_id']??null,
                'review_reason'=>$reason,'created_by_user_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            return ['event_id'=>$eid,'status'=>($s['non_ledger']??false)?'COMMITMENT':'DRAFT',
                'general_posting_id'=>$gp['general_posting_id']??null];
        },3);
    }

    private function forGeneral(object $g,bool $lock=false):?object
    {
        if(!Schema::hasTable(self::EVENTS))return null;
        $q=DB::table(self::EVENTS)->where('general_posting_id',$g->id);
        if($lock)$q->lockForUpdate();
        return $q->first();
    }
    private function savedEvidence(object $event):array
    {
        $snapshot=json_decode((string)$event->source_snapshot,true,512,JSON_THROW_ON_ERROR);
        return ['cost_amount'=>$snapshot['fingerprint_data']['cost_amount']??null,
            'cost_evidence_ref'=>$snapshot['fingerprint_data']['cost_evidence_ref']??null,
            'buyer_bank_reference'=>$snapshot['fingerprint_data']['buyer_bank_reference']??null];
    }
    public function beforeGeneralPost(object $g):void
    {
        $e=$this->forGeneral($g,true);if(!$e)return;
        if($e->status!=='DRAFT')throw new InvalidArgumentException('Tahap I15 bukan draft.');
        $s=$this->source((string)$e->stage,(string)$e->reference_id,$this->savedEvidence($e));
        if(!hash_equals((string)$e->source_fingerprint,$this->fingerprint($s)))
            throw new InvalidArgumentException('Dokumen Stock Request/GR/Invoice/Payment telah berubah sejak draft.');
        $this->prerequisites($s);
        $this->assertBalance($g,$s);
    }
    private function assertBalance(object $g,array $s):void
    {
        $lines=$this->general->previewOne((string)$g->id)['lines'];
        $expected=$this->bridge->prepare($s['company_code'],$s['outlet_id'],$this->lines($s))['lines'];
        $shape=static function(array $items):array{
            $out=[];foreach($items as $line){$key=(string)$line['account_id'];
                $out[$key][0]=($out[$key][0]??0)+self::cents((string)$line['debit'],true);
                $out[$key][1]=($out[$key][1]??0)+self::cents((string)$line['credit'],true);
            }ksort($out);return $out;
        };
        if($shape($lines)!==$shape($expected))
            throw new InvalidArgumentException('I15: akun/nominal transit, piutang, hutang atau bank tidak boleh diubah tanpa bukti sumber. Hanya memo boleh disesuaikan.');
    }
    public function afterGeneralPost(object $g,string $journalId,?string $actor):void
    {
        $e=$this->forGeneral($g,true);if(!$e)return;
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'POSTED','posted_journal_id'=>$journalId,'reversal_journal_id'=>null,'updated_at'=>now()]);
    }
    public function beforeGeneralReopen(object $g):void
    {
        $e=$this->forGeneral($g,true);if(!$e)return;
        $down=match((string)$e->stage){
            'DISPATCH_TRANSIT'=>['BUYER_RECEIPT','APB_RECEIVABLE','APB_COGS'],
            'BUYER_RECEIPT'=>['APB_RECEIVABLE','BUYER_PAYMENT'],
            'APB_RECEIVABLE'=>['APB_COGS','APB_PAYMENT_RECEIVED'],
            'BUYER_PAYMENT'=>['APB_PAYMENT_RECEIVED'],default=>[]};
        if(!$down)return;
        if(DB::table(self::EVENTS)->where('request_id',$e->request_id)->whereIn('stage',$down)
            ->whereIn('status',['DRAFT','POSTED'])->exists())
            throw new InvalidArgumentException('Reversal ditolak karena jurnal turunan aktif. Reverse atau cancel tahap turunan lebih dahulu.');
    }
    public function afterGeneralReopen(object $g,string $reversalId,?string $actor):void
    {
        $e=$this->forGeneral($g,true);if(!$e)return;
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'DRAFT','reversal_journal_id'=>$reversalId,'updated_at'=>now()]);
    }
    public function beforeGeneralDelete(object $g):void
    {
        $e=$this->forGeneral($g,true);if(!$e)return;
        if($e->status!=='DRAFT'||$e->posted_journal_id||$e->reversal_journal_id)
            throw new InvalidArgumentException('Jurnal I15 yang pernah POSTED/REVERSED tidak boleh dihapus.');
        $this->beforeGeneralReopen($g);
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'CANCELLED','general_posting_id'=>null,'updated_at'=>now()]);
    }

    public function assertNoLegacyAutoStockReceipt(string $grId):void
    {
        if(!Schema::hasTable(self::EVENTS))return;
        if(DB::table(self::EVENTS)->where('stage','BUYER_RECEIPT')
            ->where('reference_id',fn($q)=>$q->select('id')->from('wh_v3_outgoing_invoices')->where('goods_receipt_id',$grId)->limit(1))
            ->whereIn('status',['DRAFT','POSTED'])->exists())
            throw new InvalidArgumentException('GR sudah masuk draft/posted ERP V11 I15. Auto-post Finance legacy dilarang.');
    }
}
