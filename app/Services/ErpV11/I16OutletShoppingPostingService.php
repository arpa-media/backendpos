<?php

namespace App\Services\ErpV11;

use App\Services\Finance\FinanceGeneralPostingService;
use App\Support\Finance\FinanceScopeResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * I16 uses the I10/legacy GL writer, never a second journal ledger.
 * PO is a commitment only. Receipt/verified invoice creates AP; bank proof settles AP.
 */
final class I16OutletShoppingPostingService
{
    private const MAP='finance_v11_i16_maps';
    private const EVENTS='finance_v11_i16_events';
    public const STAGES=['PO_COMMITMENT','GR_ACCRUAL','PAYMENT'];
    public const ROLES=['INVENTORY','SUPPLIER_AP','INPUT_TAX','PRICE_VARIANCE','BANK'];

    public function __construct(
        private readonly I10GeneralPostingBridgeService $bridge,
        private readonly FinanceGeneralPostingService $general,
        private readonly FinanceScopeResolver $scope,
    ) {}

    public static function cents(mixed $value,bool $allowZero=false):int
    {
        $s=trim((string)$value);
        if(!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$s)) throw new InvalidArgumentException('Nominal positif maksimal dua desimal.');
        [$int,$frac]=array_pad(explode('.',$s,2),2,'');
        $out=(int)$int*100+(int)str_pad($frac,2,'0');
        if(!$allowZero&&$out<=0)throw new InvalidArgumentException('Nominal tidak boleh nol.');
        return $out;
    }
    public static function money(int $c):string{return number_format($c/100,2,'.','');}
    /** Stock movement cost has 4 decimal places; round the aggregated value once. */
    public static function stockUnits4(mixed $amount):int
    {
        $s=trim((string)$amount);
        if(!preg_match('/^\d{1,12}(?:\.\d{1,4})?$/D',$s))
            throw new InvalidArgumentException('Total cost stock ledger tidak valid.');
        [$a,$f]=array_pad(explode('.',$s,2),2,'');
        return (int)$a*10000+(int)str_pad($f,4,'0');
    }

    public function assertReady():void
    {
        $this->bridge->assertReady();
        foreach([self::MAP,self::EVENTS,'fnb_os_purchase_orders','fnb_os_goods_receipts',
            'fnb_os_gr_batches','fnb_os_po_invoices','fnb_os_gr_finance_outbox',
            'fnb_os_po_finance_outbox','fnb_os_finance_payments','stk_inventory_movements',
            'finance_general_postings'] as $table)
            if(!Schema::hasTable($table))throw new InvalidArgumentException('I16: tabel '.$table.' belum tersedia.');
    }

    private function po(string $id):object
    {
        $p=DB::table('fnb_os_purchase_orders')->where('id',$id)->first();
        if(!$p||$p->status!=='completed'||!$p->completed_at||!$p->amount_grand_total_idr)
            throw new InvalidArgumentException('PO Outlet Shopping belum Completed dan direalisasikan.');
        $company=$this->scope->resolve(null,(string)$p->outlet_id)['company_code'];
        if(!in_array($company,['BKJB','MDMF'],true))
            throw new InvalidArgumentException('I16 hanya berlaku untuk pembelian outlet BKJB/MDMF; bukan APB.');
        if(!DB::table('fnb_os_po_invoices')->where('po_id',$id)->where('outlet_id',$p->outlet_id)->exists())
            throw new InvalidArgumentException('Bukti invoice/nota PO belum diunggah.');
        return $p;
    }

    private function gr(string $id):array
    {
        $g=DB::table('fnb_os_goods_receipts')->where('id',$id)->first();
        if(!$g||$g->status!=='completed'||!$g->completed_at)
            throw new InvalidArgumentException('GR belum final/completed; partial batch yang belum final tidak dijurnal.');
        $p=$this->po((string)$g->po_id);
        if((string)$p->outlet_id!==(string)$g->outlet_id||
            (string)$p->request_id!==(string)$g->request_id)
            throw new InvalidArgumentException('Relasi GR–PO–Request tidak sesuai outlet.');
        return [$g,$p];
    }

    /** Use released physical stock movements, NOT current SKU price or a guessed PO amount. */
    private function stockValuation(object $g):array
    {
        $batches=DB::table('fnb_os_gr_batches')->where('gr_id',$g->id)
            ->where('outlet_id',$g->outlet_id)->orderBy('batch_no')->get();
        if($batches->isEmpty()||$batches->last()->mode!=='final')
            throw new InvalidArgumentException('Final batch GR belum tersedia.');
        $units4=0;$receiptIds=[];$finger=[];
        foreach($batches as $batch){
            $receiptId=(string)($batch->stock_receipt_id??'');
            if($batch->status!=='posted')throw new InvalidArgumentException('Batch GR belum berstatus posted.');
            $finger[]=['batch'=>(string)$batch->id,'mode'=>(string)$batch->mode,'receipt'=>$receiptId,'date'=>(string)$batch->receipt_date];
            if(!$receiptId)continue;
            if(in_array($receiptId,$receiptIds,true))throw new InvalidArgumentException('Duplicate stock receipt pada GR.');
            $receiptIds[]=$receiptId;
            $receipt=DB::table('stk_goods_receipts')->where('id',$receiptId)
                ->where('outlet_id',$g->outlet_id)->where('receipt_type','outlet_shopping')
                ->where('status','released')->first();
            if(!$receipt||(string)$receipt->supplier_document_number!=='FNB-OS:'.$batch->id)
                throw new InvalidArgumentException('Stock receipt bukan dari batch Outlet Shopping atau belum released.');
            $items=DB::table('stk_goods_receipt_items')->where('goods_receipt_id',$receiptId)->get(['id']);
            if($items->isEmpty())throw new InvalidArgumentException('Stock receipt tidak memiliki item.');
            foreach($items as $item){
                $mov=DB::table('stk_inventory_movements')->where('reference_type','stk_goods_receipt')
                    ->where('reference_id',$receiptId)->where('reference_line_id',$item->id)
                    ->where('movement_type','goods_receipt')->get(['id','total_cost']);
                if($mov->count()!==1)throw new InvalidArgumentException('Stock ledger GR tidak exactly-once.');
                $v=self::stockUnits4((string)$mov[0]->total_cost);
                $units4+=$v;
                $finger[]=['movement'=>(string)$mov[0]->id,'amount4'=>(string)$mov[0]->total_cost];
            }
        }
        $total=intdiv($units4+50,100);
        if($total<=0)throw new InvalidArgumentException('Belum ada nilai persediaan positif di stock ledger; hentikan posting.');
        return [$total,(string)$batches->last()->receipt_date,$finger];
    }

    private function legacyGuard(object $p,?object $g=null):void
    {
        $poOut=DB::table('fnb_os_po_finance_outbox')->where('po_id',$p->id)->first();
        if($poOut && ($poOut->status==='posted'||$poOut->finance_journal_id||$poOut->finance_general_posting_id))
            throw new InvalidArgumentException('PO sudah memiliki jurnal legacy; jangan buat V11 ganda.');
        $grId=$g?->id;
        if($grId){
            $grOut=DB::table('fnb_os_gr_finance_outbox')->where('gr_id',$grId)->first();
            if($grOut&&($grOut->status==='posted'||$grOut->finance_journal_id||$grOut->finance_general_posting_id))
                throw new InvalidArgumentException('GR sudah memiliki jurnal legacy; audit/reversal sebelum V11.');
        }
        if(DB::table('fnb_os_finance_payments')->where('po_id',$p->id)->where('status','posted')->exists())
            throw new InvalidArgumentException('PO memiliki pembayaran legacy POSTED; tidak boleh mencampur jurnal.');
        if(DB::table('finance_general_postings')->whereIn('source_key',array_filter([
            'FNB-OS-PO:'.$p->id,$grId?'FNB-OS-GR:'.$grId:null
        ]))->whereIn('status',['DRAFT','POSTED'])->exists())
            throw new InvalidArgumentException('General Posting Outlet Shopping legacy masih aktif.');
    }

    public function hasReservedLegacyPosting(string $kind,string $id):bool
    {
        if(!Schema::hasTable(self::EVENTS))return false;
        $poId=$kind==='GR'?(string)DB::table('fnb_os_goods_receipts')->where('id',$id)->value('po_id'):$id;
        return $poId!=='' && DB::table(self::EVENTS)->where('po_id',$poId)
            ->whereIn('status',['COMMITMENT','DRAFT','POSTED'])->exists();
    }
    public function assertNoLegacyPosting(string $kind,string $id):void
    {
        if($this->hasReservedLegacyPosting($kind,$id))
            throw new InvalidArgumentException('Dokumen sudah dipilih untuk ERP V11 I16. Auto-post legacy dilarang.');
    }
    private function reserveLegacyOutboxes(string $poId):void
    {
        DB::table('fnb_os_po_finance_outbox')->where('po_id',$poId)
            ->whereIn('status',['pending','failed','needs_mapping'])
            ->update(['status'=>'v11_reserved','last_error'=>'Ditangani melalui ERP V11 I16 draft-first', 'updated_at'=>now()]);
        $grIds=DB::table('fnb_os_goods_receipts')->where('po_id',$poId)->pluck('id')->all();
        if($grIds)DB::table('fnb_os_gr_finance_outbox')->whereIn('gr_id',$grIds)
            ->whereIn('status',['pending','failed','needs_mapping'])
            ->update(['status'=>'v11_reserved','last_error'=>'Ditangani melalui ERP V11 I16 draft-first','updated_at'=>now()]);
    }

    private function map(string $company,string $outlet,string $role,string $bankKey=''):string
    {
        $row=DB::table(self::MAP)->where('company_code',$company)->where('outlet_id',$outlet)
            ->where('role',$role)->where('treasury_key',$bankKey)->where('is_active',true)->first();
        if(!$row)throw new InvalidArgumentException('Mapping CoA '.$role.' belum tersedia untuk PT/outlet dan rekening ini.');
        return (string)$row->v11_coa_id;
    }

    public function maps(string $company,string $outlet):array
    {
        $this->assertReady();$this->scope->resolve($company,$outlet);
        return ['accounts'=>$this->bridge->options($company)['accounts'],
            'mapping'=>DB::table(self::MAP)->where('company_code',$company)
                ->where('outlet_id',$outlet)->orderBy('role')->get()];
    }

    public function saveMap(array $data,?string $actor):array
    {
        $this->assertReady();$company=strtoupper($data['company_code']);$outlet=(string)$data['outlet_id'];
        $this->scope->resolve($company,$outlet);
        $role=$data['role'];if(!in_array($role,self::ROLES,true))throw new InvalidArgumentException('Jenis mapping tidak sah.');
        $bank=$role==='BANK'?trim((string)($data['treasury_key']??'')):'';
        if($role==='BANK'&&$bank==='')throw new InvalidArgumentException('Kode rekening Bank/Petty Cash wajib diisi.');
        if($role!=='BANK'&&!empty($data['treasury_key']))throw new InvalidArgumentException('Treasury key hanya untuk BANK.');
        $id=(string)$data['v11_coa_id'];
        if(!$this->bridge->options($company)['accounts']->contains(fn($v)=>(string)$v->id===$id))
            throw new InvalidArgumentException('CoA PT belum postable atau belum memiliki bridge I10 yang valid.');
        $accountType=(string)DB::table('finance_v11_company_coas')->where('company_code',$company)
            ->where('id',$id)->where('is_active',true)->where('is_postable',true)->value('account_type');
        $allowedTypes=match($role){
            'SUPPLIER_AP'=>['LIABILITY'],
            'INVENTORY','INPUT_TAX','BANK'=>['ASSET'],
            'PRICE_VARIANCE'=>['EXPENSE','OTHER_EXPENSE','COGS'],
        };
        if(!in_array($accountType,$allowedTypes,true))
            throw new InvalidArgumentException('Jenis CoA '.$role.' tidak sesuai klasifikasi akuntansi '.$accountType.'.');
        $key=hash('sha256',implode('|',[$company,$outlet,$role,$bank]));
        return DB::transaction(function()use($key,$company,$outlet,$role,$bank,$id,$actor){
            $old=DB::table(self::MAP)->where('mapping_key',$key)->lockForUpdate()->first();
            if($old&&$old->v11_coa_id!==$id&&DB::table(self::EVENTS)
                ->where('company_code',$company)->where('outlet_id',$outlet)
                ->whereIn('status',['DRAFT','POSTED'])->exists())
                throw new InvalidArgumentException('Mapping sudah dipakai jurnal aktif; perubahan memerlukan prosedur cutover.');
            DB::table(self::MAP)->updateOrInsert(['mapping_key'=>$key],[
                'id'=>$old->id??(string)Str::ulid(),'company_code'=>$company,'outlet_id'=>$outlet,
                'role'=>$role,'treasury_key'=>$bank,'v11_coa_id'=>$id,'is_active'=>true,
                'updated_by_user_id'=>$actor,'created_at'=>$old->created_at??now(),'updated_at'=>now()]);
            return ['mapping_key'=>$key,'role'=>$role,'v11_coa_id'=>$id];
        },3);
    }

    /** Re-evaluates immutable PO, GR and movement/receipt evidence for staging and posting. */
    private function source(string $stage,string $reference,array $evidence=[]):array
    {
        if(!in_array($stage,self::STAGES,true))throw new InvalidArgumentException('Tahap I16 tidak dikenal.');
        $poId=$stage==='PO_COMMITMENT'?$reference:
            ($stage==='GR_ACCRUAL'?(string)DB::table('fnb_os_goods_receipts')->where('id',$reference)->value('po_id'):(string)($evidence['po_id']??''));
        if($poId==='')throw new InvalidArgumentException('PO source tidak ditemukan.');
        $p=$this->po($poId);$company=$this->scope->resolve(null,$p->outlet_id)['company_code'];
        $this->legacyGuard($p,$stage==='GR_ACCRUAL'?DB::table('fnb_os_goods_receipts')->where('id',$reference)->first():null);
        $grand=self::cents((string)$p->amount_grand_total_idr);$invoiceRows=DB::table('fnb_os_po_invoices')
            ->where('po_id',$p->id)->where('outlet_id',$p->outlet_id)->orderBy('id')
            ->limit(21)->get(['id','sha256','storage_disk','storage_path']);
        if($invoiceRows->isEmpty()||$invoiceRows->count()>20)
            throw new InvalidArgumentException('Bukti nota tidak tersedia atau melampaui batas 20 file per PO.');
        foreach($invoiceRows as $proof){
            if($proof->storage_disk!=='local'||!Storage::disk('local')->exists($proof->storage_path))
                throw new InvalidArgumentException('File nota/invoice asli tidak tersedia di storage privat.');
            $stream=Storage::disk('local')->readStream($proof->storage_path);
            if(!$stream)throw new InvalidArgumentException('File invoice tidak dapat diverifikasi.');
            try{$ctx=hash_init('sha256');hash_update_stream($ctx,$stream);$actual=hash_final($ctx);}
            finally{fclose($stream);}
            if(!hash_equals((string)$proof->sha256,$actual))
                throw new InvalidArgumentException('Checksum file nota/invoice tidak sesuai source.');
        }
        $base=['stage'=>$stage,'reference_id'=>$reference,'po_id'=>(string)$p->id,'outlet_id'=>(string)$p->outlet_id,
            'company_code'=>$company,'reference_no'=>(string)$p->po_number,'amount'=>self::money($grand),
            'inventory_amount'=>null,'variance_amount'=>null,'input_tax_amount'=>null,'business_date'=>CarbonImmutable::parse($p->completed_at)
                ->timezone('Asia/Makassar')->toDateString(),
            'fingerprint_data'=>['po_id'=>$p->id,'completed_at'=>(string)$p->completed_at,
                'po_amount'=>self::money($grand),'completion_hash'=>(string)$p->completion_hash,
                'invoice_sha'=>$invoiceRows->map(fn($v)=>[$v->id,$v->sha256])->all()]];
        if($stage==='PO_COMMITMENT'){ $this->assertCompanyAtDate($company,(string)$p->outlet_id,$base['business_date']); return $base+['non_ledger'=>true]; }
        if($stage==='GR_ACCRUAL'){
            [$g,$p2]=$this->gr($reference);
            [$stock,$date,$movements]=$this->stockValuation($g);
            $tax=self::cents((string)($p->tax_idr??'0'),true);
            if($tax>$grand)throw new InvalidArgumentException('PPN input melebihi nilai invoice.');
            $delta=$grand-$stock-$tax;
            $hasShort=DB::table('fnb_os_goods_receipt_items')->where('gr_id',$g->id)
                ->where('qty_received_uom','<',DB::raw('qty_expected_uom'))->exists();
            if($hasShort){
                $items=DB::table('fnb_os_goods_receipt_items as gi')
                    ->join('fnb_os_purchase_order_items as pi','pi.id','=','gi.po_item_id')
                    ->where('gi.gr_id',$g->id)->get(['gi.qty_received_uom','pi.actual_unit_price_idr','pi.actual_line_total_idr']);
                $priced=0;
                foreach($items as $it){
                    if($it->actual_unit_price_idr===null||$it->actual_line_total_idr===null)
                        throw new InvalidArgumentException('Partial/short GR belum memiliki harga realisasi setiap baris.');
                    $expected=(int)round((float)$it->qty_received_uom*(float)$it->actual_unit_price_idr);
                    if(abs($expected-(int)$it->actual_line_total_idr)>1)
                        throw new InvalidArgumentException('Invoice masih menagih kuantitas yang tidak diterima. Koreksi invoice/PO terlebih dahulu.');
                    $priced+=(int)$it->actual_line_total_idr;
                }
                if(abs($priced+(int)$p->tax_idr+(int)$p->shipping_idr-(int)$p->discount_idr-($grand/100))>1)
                    throw new InvalidArgumentException('Grand Total PO partial belum berdasarkan kuantitas diterima.');
            }
            $approval=trim((string)($evidence['variance_evidence_ref']??''));
            if($delta!==0&&mb_strlen($approval)<12)
                throw new InvalidArgumentException('Selisih invoice versus stock ledger perlu referensi persetujuan alokasi Finance minimal 12 karakter.');
            $base['amount']=self::money($grand);$base['inventory_amount']=self::money($stock);
            $base['variance_amount']=self::money(abs($delta));$base['input_tax_amount']=self::money($tax);$base['business_date']=$date;
            $base['gr_id']=(string)$g->id;
            $this->assertCompanyAtDate($company,(string)$p->outlet_id,$date);
            $base['fingerprint_data']+=['gr_id'=>$g->id,'gr_completed_at'=>(string)$g->completed_at,
                'stock_valuation'=>self::money($stock),'input_tax'=>self::money($tax),'movements'=>$movements,
                'variance_evidence_ref'=>$approval,'short_close'=>$hasShort];
            return $base;
        }
        $amount=self::cents((string)($evidence['amount']??''));
        $date=(string)($evidence['payment_date']??'');
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)||
            CarbonImmutable::parse($date)->toDateString()!==$date||$date>now('Asia/Makassar')->toDateString())
            throw new InvalidArgumentException('Tanggal pembayaran harus tanggal valid, tidak di masa depan.');
        $bank=trim((string)($evidence['bank_key']??''));$ref=trim((string)($evidence['bank_reference']??''));
        if($bank===''||mb_strlen($ref)<6)throw new InvalidArgumentException('Rekening dan referensi mutasi bank wajib diisi.');
        $path=(string)($evidence['proof_path']??'');$sha=(string)($evidence['proof_sha256']??'');
        if($path!==''&&(!Storage::disk('local')->exists($path)||hash('sha256',Storage::disk('local')->get($path))!==$sha))
            throw new InvalidArgumentException('Bukti bank privat hilang atau checksum berubah.');
        $this->assertCompanyAtDate($company,(string)$p->outlet_id,$date);
        $base['amount']=self::money($amount);$base['business_date']=$date;
        $base['bank_key']=$bank;$base['reference_no']=$ref;
        $base['fingerprint_data']+=['payment_key'=>$reference,'amount'=>self::money($amount),
            'date'=>$date,'bank_key'=>$bank,'bank_reference'=>$ref,'proof_sha256'=>$sha];
        return $base;
    }

    /** F11: reuse canonical GR/stock-ledger/nota validation without I10 bridge. */
    public function inspectNativeGr(string $reference, array $evidence = []): array
    {
        foreach (['fnb_os_purchase_orders', 'fnb_os_goods_receipts', 'fnb_os_gr_batches',
            'fnb_os_po_invoices', 'stk_inventory_movements', 'finance_v11_i16_events'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('F11: sumber GR belum tersedia: '.$table);
        }
        return $this->source('GR_ACCRUAL', $reference, $evidence);
    }

    /** Called inside the same transaction/PO lock as native F11 event + GP. */
    public function reserveLegacyForNative(string $poId): void
    {
        $this->reserveLegacyOutboxes($poId);
    }

    private function assertCompanyAtDate(string $company,string $outlet,string $date):void
    {
        $valid=DB::table('finance_outlet_company_mappings')->where('outlet_id',$outlet)
            ->where('company_code',$company)->where('is_active',true)
            ->where(fn($q)=>$q->whereNull('effective_from')->orWhere('effective_from','<=',$date))
            ->where(fn($q)=>$q->whereNull('effective_to')->orWhere('effective_to','>=',$date))->exists();
        if(!$valid)throw new InvalidArgumentException('Mapping PT tidak aktif pada business date sumber. Periksa histori outlet.');
    }

    private function fingerprint(array $s):string{return hash('sha256',json_encode($s['fingerprint_data'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));}
    private function event(string $stage,string $ref):?object{return DB::table(self::EVENTS)->where('stage',$stage)->where('reference_id',$ref)->first();}
    private function requirePosted(string $stage,string $ref):object
    {
        $e=$this->event($stage,$ref);
        if(!$e||$e->status!=='POSTED'||!$e->general_posting_id)throw new InvalidArgumentException('Jurnal '.$stage.' wajib POSTED terlebih dahulu.');
        return $e;
    }
    private function prerequisites(array $s):void
    {
        if($s['stage']==='PAYMENT'){
            $gr=DB::table('fnb_os_goods_receipts')->where('po_id',$s['po_id'])->first();
            if(!$gr)throw new InvalidArgumentException('GR untuk PO ini belum dibuat.');
            $parent=$this->requirePosted('GR_ACCRUAL',(string)$gr->id);
            $repeatBankRef=DB::table(self::EVENTS)->where('po_id',$s['po_id'])->where('stage','PAYMENT')
                ->where('reference_id','!=',$s['reference_id'])->whereIn('status',['DRAFT','POSTED'])
                ->where('source_snapshot->fingerprint_data->bank_reference',$s['fingerprint_data']['bank_reference'])
                ->where('source_snapshot->fingerprint_data->bank_key',$s['fingerprint_data']['bank_key'])->exists();
            if($repeatBankRef)throw new InvalidArgumentException('Referensi bank dan rekening ini sudah digunakan pada pembayaran aktif.');
            $used=0;
            foreach(DB::table(self::EVENTS)->where('po_id',$s['po_id'])->where('stage','PAYMENT')
                ->where('reference_id','!=',$s['reference_id'])->whereIn('status',['DRAFT','POSTED'])->get(['amount']) as $x)
                $used+=self::cents((string)$x->amount);
            if($used+self::cents($s['amount'])>self::cents((string)$parent->amount))
                throw new InvalidArgumentException('Total pembayaran termasuk draft melampaui hutang GR.');
        }
    }
    private function lines(array $s):array
    {
        $company=$s['company_code'];$outlet=$s['outlet_id'];$stage=$s['stage'];$v=self::cents($s['amount']);
        if($stage==='PAYMENT'){
            $ap=$this->map($company,$outlet,'SUPPLIER_AP');$bank=$this->map($company,$outlet,'BANK',$s['bank_key']);
            if($ap===$bank)throw new InvalidArgumentException('Akun hutang dan rekening harus berbeda.');
            return [['v11_coa_id'=>$ap,'debit'=>$s['amount'],'credit'=>'0.00','description'=>'Pelunasan hutang supplier'],
                ['v11_coa_id'=>$bank,'debit'=>'0.00','credit'=>$s['amount'],'description'=>'Bank out sesuai mutasi']];
        }
        $inv=$this->map($company,$outlet,'INVENTORY');$ap=$this->map($company,$outlet,'SUPPLIER_AP');
        $stock=self::cents($s['inventory_amount']);$tax=self::cents($s['input_tax_amount']??'0',true);$delta=$v-$stock-$tax;
        $rows=[['v11_coa_id'=>$inv,'debit'=>self::money($stock),'credit'=>'0.00','description'=>'Stok diterima menurut ledger'],
            ['v11_coa_id'=>$ap,'debit'=>'0.00','credit'=>self::money($v),'description'=>'Hutang invoice realisasi']];
        if($tax>0){$taxCoa=$this->map($company,$outlet,'INPUT_TAX');
            if(in_array($taxCoa,[$inv,$ap],true))throw new InvalidArgumentException('CoA PPN masukan harus terpisah dari inventory/AP.');
            $rows[]=['v11_coa_id'=>$taxCoa,'debit'=>self::money($tax),'credit'=>'0.00','description'=>'PPN masukan sesuai invoice'];
        }
        if($delta!==0){$var=$this->map($company,$outlet,'PRICE_VARIANCE');
            if(in_array($var,array_filter([$inv,$ap,$taxCoa??null]),true))throw new InvalidArgumentException('CoA varians harus berbeda dari persediaan/hutang.');
            $rows[]=['v11_coa_id'=>$var,'debit'=>$delta>0?self::money($delta):'0.00',
                'credit'=>$delta<0?self::money(-$delta):'0.00','description'=>'Alokasi selisih harga aktual terverifikasi'];
        }
        if($inv===$ap)throw new InvalidArgumentException('Akun persediaan dan hutang tidak boleh sama.');
        return $rows;
    }

    public function listing(string $company,array $allowedOutlets,bool $corporate):array
    {
        $this->assertReady();
        $q=DB::table('fnb_os_purchase_orders as p')->leftJoin('fnb_os_goods_receipts as g','g.po_id','=','p.id')
            ->join('finance_outlet_company_mappings as m','m.outlet_id','=','p.outlet_id')
            ->where('m.is_active',true)->where('m.company_code',$company)
            // ERP-FZ05:LIST-APPROVED-OS — approved PO visible before GR/invoice, no fake amount.
            ->whereIn('p.status',['approved','realizing','completed'])->when(!$corporate,fn($q)=>$q->whereIn('p.outlet_id',$allowedOutlets))
            ->distinct()->orderByRaw("CASE WHEN p.status IN ('approved','realizing') THEN 0 ELSE 1 END")
            ->orderByDesc('p.updated_at')->limit(80);
        // ERP-FZ04:I16-COMPLETED-DATE — date display only; no lifecycle mutation.
        return ['items'=>$q->get(['p.id','p.po_number','p.completed_at','p.request_date','p.outlet_id','p.amount_grand_total_idr','p.supplier_name_snapshot',
            'g.id as gr_id',DB::raw('COALESCE(g.status,p.status) as gr_status')])->map(fn($v)=>(array)$v)->all()];
    }
    public function preview(string $stage,string $reference,array $evidence=[]):array
    {
        $this->assertReady();$s=$this->source($stage,$reference,$evidence);
        $old=$this->event($stage,$reference);
        $out=['source'=>$s,'existing'=>$old?(array)$old:null,'ready'=>false,'lines'=>[],'blockers'=>[]];
        if($old){$out['blockers'][]='Event sudah tercatat dengan status '.$old->status;return $out;}
        try{$this->prerequisites($s);
            if(!($s['non_ledger']??false)){
                $lines=$this->lines($s);$this->bridge->prepare($s['company_code'],$s['outlet_id'],$lines);$out['lines']=$lines;
            }
            $out['ready']=true;
        }catch(InvalidArgumentException $e){$out['blockers'][]=$e->getMessage();}
        return $out;
    }
    public function stage(string $stage,string $ref,array $evidence,?string $actor,string $reason,?UploadedFile $proof=null):array
    {
        if(mb_strlen(trim($reason))<10)throw new InvalidArgumentException('Alasan Finance minimal 10 karakter.');
        $proofPath=null;
        try{
            if($stage==='PAYMENT'){
                if(!$proof)throw new InvalidArgumentException('Bukti transfer PDF/JPG/PNG wajib dilampirkan.');
                $proofPath=$proof->store('finance/v11/i16/payments','local');
                if(!$proofPath)throw new InvalidArgumentException('Bukti pembayaran gagal disimpan.');
                $evidence['proof_path']=$proofPath;
                $evidence['proof_sha256']=hash('sha256',Storage::disk('local')->get($proofPath));
            }
            $result=DB::transaction(function()use($stage,$ref,$evidence,$actor,$reason){
                $this->assertReady();
                $poId=$stage==='PO_COMMITMENT'?$ref:($stage==='GR_ACCRUAL'?
                    (string)DB::table('fnb_os_goods_receipts')->where('id',$ref)->value('po_id'):(string)($evidence['po_id']??''));
                $po=DB::table('fnb_os_purchase_orders')->where('id',$poId)->lockForUpdate()->first();
                if(!$po)throw new InvalidArgumentException('PO tidak ditemukan.');
                // Same lock used by the legacy outbox worker/payment to serialize cutover.
                DB::table('fnb_os_po_finance_outbox')->where('po_id',$poId)->lockForUpdate()->first();
                if($this->event($stage,$ref))throw new InvalidArgumentException('Source key sudah dipakai; tidak boleh double posting.');
                $s=$this->source($stage,$ref,$evidence);$this->prerequisites($s);
                if($stage==='PAYMENT' && empty($evidence['proof_sha256']))throw new InvalidArgumentException('Bukti pembayaran tidak ada.');
                $preview=$this->preview($stage,$ref,$evidence);
                if(!$preview['ready'])throw new InvalidArgumentException(implode(' | ',$preview['blockers']));
                $gp=null;
                if(!($s['non_ledger']??false)){
                    $gp=$this->bridge->stage(['company_code'=>$s['company_code'],'outlet_id'=>$s['outlet_id'],
                        'lines'=>$preview['lines'],'source_module'=>$stage==='PAYMENT'?'SETTLEMENT':'PERSEDIAAN',
                        'source_identity'=>'I16:'.$stage.':'.$ref,'business_date'=>$s['business_date'],
                        'marking'=>'UNMARKING','reference_no'=>$s['reference_no'],
                        'description'=>'Outlet Shopping · '.$stage.' · '.$s['reference_no']],$actor);
                }
                $id=(string)Str::ulid();DB::table(self::EVENTS)->insert([
                    'id'=>$id,'stage'=>$stage,'reference_id'=>$ref,'po_id'=>$s['po_id'],
                    'gr_id'=>$s['gr_id']??null,'company_code'=>$s['company_code'],'outlet_id'=>$s['outlet_id'],
                    'status'=>($s['non_ledger']??false)?'COMMITMENT':'DRAFT','amount'=>$s['amount'],
                    'inventory_amount'=>$s['inventory_amount'],'variance_amount'=>$s['variance_amount'],'input_tax_amount'=>$s['input_tax_amount'],
                    'business_date'=>$s['business_date'],'source_fingerprint'=>$this->fingerprint($s),
                    'source_snapshot'=>json_encode($s,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                    'general_posting_id'=>$gp['general_posting_id']??null,
                    'proof_storage_path'=>$evidence['proof_path']??null,'proof_sha256'=>$evidence['proof_sha256']??null,
                    'review_reason'=>$reason,'created_by_user_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
                $this->reserveLegacyOutboxes($s['po_id']);
                return ['event_id'=>$id,'status'=>($s['non_ledger']??false)?'COMMITMENT':'DRAFT',
                    'general_posting_id'=>$gp['general_posting_id']??null];
            },3);
            return $result;
        }catch(\Throwable $e){if($proofPath)Storage::disk('local')->delete($proofPath);throw $e;}
    }

    private function eventByGP(object $g,bool $lock=false):?object
    {
        if(!Schema::hasTable(self::EVENTS))return null;
        $q=DB::table(self::EVENTS)->where('general_posting_id',$g->id);
        if($lock)$q->lockForUpdate();return $q->first();
    }
    private function replay(object $e):array
    {
        $snapshot=json_decode((string)$e->source_snapshot,true,512,JSON_THROW_ON_ERROR);
        $evidence=['po_id'=>$snapshot['po_id']??null,'amount'=>$snapshot['amount']??null,
            'payment_date'=>$snapshot['business_date']??null,'bank_key'=>$snapshot['bank_key']??null,
            'bank_reference'=>$snapshot['reference_no']??null,
            'variance_evidence_ref'=>$snapshot['fingerprint_data']['variance_evidence_ref']??null,
            'proof_path'=>$e->proof_storage_path,'proof_sha256'=>$e->proof_sha256];
        $s=$this->source($e->stage,$e->reference_id,$evidence);
        if(!hash_equals((string)$e->source_fingerprint,$this->fingerprint($s)))
            throw new InvalidArgumentException('Source Invoice/GR/Stock Ledger/Bank telah berubah sejak draft.');
        return $s;
    }
    public function beforeGeneralPost(object $g):void
    {
        $e=$this->eventByGP($g,true);if(!$e)return;
        if($e->status!=='DRAFT')throw new InvalidArgumentException('Jurnal I16 bukan DRAFT.');
        $s=$this->replay($e);$this->prerequisites($s);
        $this->assertCriticalLines($g,$s);
    }
    private function assertCriticalLines(object $g,array $s):void
    {
        $actual=$this->general->previewOne((string)$g->id)['lines'];
        $expected=$this->bridge->prepare($s['company_code'],$s['outlet_id'],$this->lines($s))['lines'];
        $shape=static function($lines){$r=[];foreach($lines as $l){
            $id=(string)$l['account_id'];$r[$id][0]=($r[$id][0]??0)+self::cents((string)$l['debit'],true);
            $r[$id][1]=($r[$id][1]??0)+self::cents((string)$l['credit'],true);
        }ksort($r);return $r;};
        if($shape($actual)!==$shape($expected))
            throw new InvalidArgumentException('Nominal/akun persediaan, hutang, variance atau bank harus cocok dengan sumber. Koreksi dokumen/bukti dulu.');
    }
    public function afterGeneralPost(object $g,string $journalId,?string $actor):void
    {
        $e=$this->eventByGP($g,true);if(!$e)return;
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'POSTED','posted_journal_id'=>$journalId,
            'reversal_journal_id'=>null,'updated_at'=>now()]);
    }
    public function beforeGeneralReopen(object $g):void
    {
        $e=$this->eventByGP($g,true);if(!$e)return;
        if($e->stage==='GR_ACCRUAL'&&DB::table(self::EVENTS)->where('po_id',$e->po_id)
            ->where('stage','PAYMENT')->whereIn('status',['DRAFT','POSTED'])->exists())
            throw new InvalidArgumentException('Reversal accrual ditahan: pembayaran aktif harus dibalik lebih dahulu.');
    }
    public function afterGeneralReopen(object $g,string $reversalId,?string $actor):void
    {
        $e=$this->eventByGP($g,true);if(!$e)return;
        // A reversed payment releases AP outstanding. Its source remains immutable and cannot be reposted.
        // A reversed accrual returns to draft only when no downstream payments are active.
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>$e->stage==='PAYMENT'?'REVERSED':'DRAFT',
            'reversal_journal_id'=>$reversalId,'updated_at'=>now()]);
    }
    public function beforeGeneralDelete(object $g):void
    {
        $e=$this->eventByGP($g,true);if(!$e)return;
        if($e->status!=='DRAFT'||$e->posted_journal_id||$e->reversal_journal_id)
            throw new InvalidArgumentException('Histori jurnal I16 pernah POSTED/REVERSED; hapus draft ditolak.');
        $this->beforeGeneralReopen($g);
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'CANCELLED','general_posting_id'=>null,'updated_at'=>now()]);
    }
}
