<?php

namespace App\Services\Finance;

use App\Services\ErpV11\I16OutletShoppingPostingService;
use App\Support\Finance\FinanceScopeResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * F11 source control: cross-company READ, native V11 outlet GR DRAFT only.
 * APB paired intercompany postings and supplier payment wait for PT POST cutover.
 */
final class FinanceF11StockShoppingService
{
    private const MAP = 'finance_v11_i16_maps';
    private const EVENTS = 'finance_v11_i16_events';
    private const ROLES = [
        'INVENTORY' => ['ASSET'],
        'SUPPLIER_AP' => ['LIABILITY'],
        'INPUT_TAX' => ['ASSET'],
        'PRICE_VARIANCE' => ['EXPENSE', 'OTHER_EXPENSE', 'COGS'],
    ];

    public function __construct(
        private readonly I16OutletShoppingPostingService $engine,
        private readonly FinanceGeneralPostingService $gp,
        private readonly FinanceScopeResolver $scope,
    ) {}

    public function workspace(string $company): array
    {
        $this->assertSchema();
        $this->scope->resolve($company, null);
        $stock = DB::table('stk_requests as r')
            ->join('pur_purchase_orders as p', 'p.stock_request_id', '=', 'r.id')
            ->join('finance_outlet_company_mappings as m', 'm.outlet_id', '=', 'r.outlet_id')
            ->leftJoin('outlets as o', 'o.id', '=', 'r.outlet_id')
            ->where('p.source_type', 'warehouse')->where('m.is_active', true)
            ->when($company === 'APB', fn ($q) => $q->whereIn('m.company_code', ['BKJB', 'MDMF']),
                fn ($q) => $q->where('m.company_code', $company))
            ->orderByDesc('r.created_at')->limit(80)
            ->get(['r.id', 'r.request_number', 'r.outlet_id', 'o.name as outlet_name', 'm.company_code as buyer_company',
                'r.request_date', 'r.status', 'p.id as po_id', 'p.po_number', 'p.status as po_status', 'p.total_amount']);
        $shopping = $company === 'APB' ? [] : DB::table('fnb_os_purchase_orders as p')
            ->join('fnb_os_goods_receipts as g', 'g.po_id', '=', 'p.id')
            ->join('finance_outlet_company_mappings as m', 'm.outlet_id', '=', 'p.outlet_id')
            ->leftJoin('outlets as o', 'o.id', '=', 'p.outlet_id')
            ->where('p.status', 'completed')->where('m.is_active', true)->where('m.company_code', $company)
            ->orderByDesc('p.completed_at')->limit(80)
            ->get(['p.id', 'p.po_number', 'p.outlet_id', 'o.name as outlet_name', 'p.amount_grand_total_idr',
                'p.supplier_name_snapshot', 'g.id as gr_id', 'g.status as gr_status', 'g.completed_at as gr_completed_at']);
        $stockEvents = DB::table('finance_v11_i15_events')->where('company_code', $company)
            ->orderByDesc('created_at')->limit(80)
            ->get(['id', 'request_id', 'stage', 'status', 'amount', 'business_date', 'general_posting_id']);
        $shoppingEvents = $company === 'APB' ? [] : DB::table(self::EVENTS)->where('company_code', $company)
            ->orderByDesc('created_at')->limit(80)
            ->get(['id', 'po_id', 'gr_id', 'stage', 'status', 'amount', 'inventory_amount',
                'business_date', 'general_posting_id']);
        return ['company_code' => $company, 'stock_requests' => $stock,
            'shopping_orders' => $shopping, 'stock_events' => $stockEvents,
            'shopping_events' => $shoppingEvents, 'pt_writer' => 'LOCKED', 'gl_posted' => false];
    }

    public function details(string $kind, string $id): array
    {
        $this->assertSchema();
        if ($kind === 'STOCK') {
            $request = DB::table('stk_requests')->where('id', $id)->first(['id','request_number','outlet_id','request_date','status']);
            if (!$request) throw new InvalidArgumentException('Stock Request tidak ditemukan.');
            $this->scope->resolve(null, (string) $request->outlet_id);
            $invoices = DB::table('wh_v3_outgoing_invoices')->where('source_type', 'stock_request')
                ->where('source_id', $id)->limit(50)->get(['id','invoice_number','status','grand_total','stock_valuation_total']);
            return [
                'kind' => $kind, 'source' => $request,
                'po' => DB::table('pur_purchase_orders')->where('stock_request_id', $id)
                    ->where('source_type','warehouse')->limit(30)->get(['id','po_number','status','total_amount']),
                'dispatch' => DB::table('wh_v3_delivery_orders')->where('source_type','stock_request')
                    ->where('source_id',$id)->limit(40)->get(['id','delivery_number','status','dispatched_at']),
                'goods_receipts' => DB::table('wh_v3_goods_receipts as g')
                    ->join('wh_v3_delivery_orders as d','d.id','=','g.delivery_order_id')
                    ->where('d.source_type','stock_request')->where('d.source_id',$id)->limit(40)
                    ->get(['g.id','g.goods_receipt_number','g.status','g.outgoing_invoice_id']),
                'invoices' => $invoices,
                'payments' => DB::table('wh_v3_invoice_payments')->where('document_source','auto_outgoing')
                    ->whereIn('document_id',$invoices->pluck('id')->all())->limit(80)
                    ->get(['id','payment_number','amount','payment_date','status']),
                'events' => DB::table('finance_v11_i15_events')->where('request_id',$id)
                    ->orderBy('created_at')->get(['id','stage','company_code','status','amount','general_posting_id']),
            ];
        }
        if ($kind !== 'SHOPPING') throw new InvalidArgumentException('Jenis dokumen tidak dikenal.');
        $po = DB::table('fnb_os_purchase_orders')->where('id', $id)
            ->first(['id','po_number','outlet_id','supplier_name_snapshot','status','amount_grand_total_idr']);
        if (!$po) throw new InvalidArgumentException('PO Outlet Shopping tidak ditemukan.');
        $this->scope->resolve(null, (string) $po->outlet_id);
        return [
            'kind' => $kind, 'source' => $po,
            'goods_receipts' => DB::table('fnb_os_goods_receipts')->where('po_id', $id)
                ->orderBy('completed_at')->get(['id','status','completed_at']),
            'invoices' => DB::table('fnb_os_po_invoices')->where('po_id',$id)
                ->get(['id','original_name','uploaded_at']),
            'events' => DB::table(self::EVENTS)->where('po_id',$id)->orderBy('created_at')
                ->get(['id','stage','status','amount','inventory_amount','business_date','general_posting_id']),
        ];
    }

    public function mappings(string $company, string $outlet): array
    {
        $this->scope->resolve($company,$outlet);
        $this->assertSchema();
        return ['roles'=>array_keys(self::ROLES),
            'accounts'=>DB::table('finance_v11_company_coas')->where('company_code',$company)
                ->where('is_active',true)->where('is_postable',true)->where('is_header',false)
                ->orderBy('code')->get(['id','code','name','account_type','normal_balance']),
            'mapping'=>DB::table(self::MAP)->where('company_code',$company)
                ->where('outlet_id',$outlet)->whereIn('role',array_keys(self::ROLES))
                ->where('treasury_key','')->where('is_active',true)->get(['role','v11_coa_id'])];
    }

    public function saveMapping(string $company,string $outlet,string $role,string $accountId,?string $actor):array
    {
        $this->scope->resolve($company,$outlet);
        $this->account($company,$accountId,$role);
        $key=hash('sha256',implode('|',[$company,$outlet,$role,'']));
        return DB::transaction(function()use($key,$company,$outlet,$role,$accountId,$actor):array{
            $old=DB::table(self::MAP)->where('mapping_key',$key)->lockForUpdate()->first();
            if ($old && (string)$old->v11_coa_id!==$accountId
                && DB::table(self::EVENTS)->where('company_code',$company)->where('outlet_id',$outlet)
                    ->whereIn('status',['DRAFT','POSTED'])->exists())
                throw new InvalidArgumentException('Mapping telah digunakan jurnal aktif. Audit cutover dulu.');
            DB::table(self::MAP)->updateOrInsert(['mapping_key'=>$key],[
                'id'=>$old->id??(string)Str::ulid(),'company_code'=>$company,'outlet_id'=>$outlet,
                'role'=>$role,'treasury_key'=>'','v11_coa_id'=>$accountId,'is_active'=>true,
                'updated_by_user_id'=>$actor,'created_at'=>$old->created_at??now(),'updated_at'=>now(),
            ]);
            return ['role'=>$role,'v11_coa_id'=>$accountId];
        },3);
    }

    public function previewAccrual(string $grId,string $varianceEvidence='',bool $hf04ExistingSource=false):array
    {
        $this->assertSchema();
        $s=$this->engine->inspectNativeGr($grId,['variance_evidence_ref'=>$varianceEvidence]);
        $company=(string)$s['company_code'];$outlet=(string)$s['outlet_id'];
        $this->scope->resolve($company,$outlet);
        if (!in_array($company,['BKJB','MDMF'],true))throw new InvalidArgumentException('F11 native GR hanya untuk BKJB/MDMF. APB belum sertifikasi.');
        if (!$hf04ExistingSource && DB::table(self::EVENTS)->where('stage','GR_ACCRUAL')->where('reference_id',$grId)->exists())
            throw new InvalidArgumentException('GR ini sudah memiliki histori accrual; dilarang duplikat.');
        $gross=I16OutletShoppingPostingService::cents($s['amount']);
        $stock=I16OutletShoppingPostingService::cents($s['inventory_amount']);
        $tax=I16OutletShoppingPostingService::cents($s['input_tax_amount']??'0.00',true);
        $delta=$gross-$stock-$tax;
        $rows=[];
        $add=function(string $role,int $d,int $c,string $label)use(&$rows,$company,$outlet):void{
            if ($d===0&&$c===0)return;
            $mapped=$this->mapped($company,$outlet,$role);
            $rows[]=['v11_coa_id'=>(string)$mapped->id,'account_code'=>(string)$mapped->code,
                'account_name'=>(string)$mapped->name,'debit'=>I16OutletShoppingPostingService::money($d),
                'credit'=>I16OutletShoppingPostingService::money($c),'description'=>$label];
        };
        $add('INVENTORY',$stock,0,'Persediaan sesuai nilai stock ledger GR');
        $add('INPUT_TAX',$tax,0,'Pajak masukan sesuai nota');
        $add('PRICE_VARIANCE',max(0,$delta),max(0,-$delta),'Selisih harga realisasi yang disetujui');
        $add('SUPPLIER_AP',0,$gross,'Hutang supplier sesuai invoice');
        $debit=0;$credit=0;$ids=[];
        foreach($rows as $line){
            $debit+=I16OutletShoppingPostingService::cents($line['debit'],true);
            $credit+=I16OutletShoppingPostingService::cents($line['credit'],true);
            $ids[]=$line['v11_coa_id'];
        }
        if ($debit<=0||$debit!==$credit||count($rows)!==count(array_unique($ids)))
            throw new InvalidArgumentException('Akun jurnal harus berbeda dan total debit/kredit sama sampai sen.');
        $sourceSha=hash('sha256',json_encode($s,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        return ['ready'=>true,'source'=>$s,'lines'=>$rows,
            'total_debit'=>I16OutletShoppingPostingService::money($debit),
            'total_credit'=>I16OutletShoppingPostingService::money($credit),
            'source_sha256'=>$sourceSha,
            'plan_sha256'=>hash('sha256',json_encode([$sourceSha,$rows],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)),
            'gl_posted'=>false];
    }

    public function stageAccrual(string $grId,string $varianceEvidence,string $sourceSha,string $planSha,?string $actor):array
    {
        return DB::transaction(function()use($grId,$varianceEvidence,$sourceSha,$planSha,$actor):array{
            $gr=DB::table('fnb_os_goods_receipts')->where('id',$grId)->first(['id','po_id']);
            if (!$gr)throw new InvalidArgumentException('GR tidak ditemukan.');
            $po=DB::table('fnb_os_purchase_orders')->where('id',$gr->po_id)->lockForUpdate()->first();
            if (!$po)throw new InvalidArgumentException('PO induk GR tidak ditemukan.');
            DB::table('fnb_os_po_finance_outbox')->where('po_id',$po->id)->lockForUpdate()->first();
            $p=$this->previewAccrual($grId,$varianceEvidence);
            if (!hash_equals($p['source_sha256'],$sourceSha)||!hash_equals($p['plan_sha256'],$planSha))
                throw new InvalidArgumentException('Valuasi sumber atau mapping akun berubah sejak preview. Review ulang.');
            $s=$p['source'];
            $identity='ERP_F11_I16:GR_ACCRUAL:'.strtoupper($grId);
            $key='ERP11:'.$s['company_code'].':'.$s['outlet_id'].':OUTLET_SHOPPING:'.hash('sha256',$identity);
            $gp=$this->gp->stageNativeV11System([
                'source_key'=>$key,'source_identity'=>$identity,'source_code'=>'ERP11_OUTLET_SHOP',
                'source_module'=>'OUTLET_SHOPPING','company_code'=>$s['company_code'],'outlet_id'=>$s['outlet_id'],
                'business_date'=>$s['business_date'],'journal_date'=>$s['business_date'],
                'marking'=>'UNMARKING','reference_no'=>$s['reference_no'],
                'description'=>'Outlet Shopping · GR Accrual · '.$s['reference_no'],
                'metadata'=>['f11_source_sha256'=>$p['source_sha256']],
            ],array_map(static fn(array $row):array=>[
                'v11_coa_id'=>$row['v11_coa_id'],'debit'=>$row['debit'],'credit'=>$row['credit'],
                'description'=>$row['description'],
            ],$p['lines']),$actor);
            if (($gp['status']??'')!=='DRAFT'||($gp['idempotent']??false))
                throw new InvalidArgumentException('GP sumber sudah tersedia; jangan menambah jurnal duplikat.');
            $id=(string)Str::ulid();
            DB::table(self::EVENTS)->insert([
                'id'=>$id,'stage'=>'GR_ACCRUAL','reference_id'=>$grId,'po_id'=>$s['po_id'],
                'gr_id'=>$grId,'company_code'=>$s['company_code'],'outlet_id'=>$s['outlet_id'],
                'status'=>'DRAFT','amount'=>$s['amount'],'inventory_amount'=>$s['inventory_amount'],
                'variance_amount'=>$s['variance_amount'],'input_tax_amount'=>$s['input_tax_amount'],
                'business_date'=>$s['business_date'],
                'source_fingerprint'=>hash('sha256',json_encode($s['fingerprint_data'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)),
                'source_snapshot'=>json_encode($s,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                'general_posting_id'=>$gp['general_posting_id'],'proof_storage_path'=>null,'proof_sha256'=>null,
                'review_reason'=>'F11: valuasi GR/nota/stock ledger terverifikasi dan akun V11 dibekukan',
                'created_by_user_id'=>$actor,'created_at'=>now(),'updated_at'=>now(),
            ]);
            $this->engine->reserveLegacyForNative((string)$s['po_id']);
            return ['event_id'=>$id,'general_posting_id'=>$gp['general_posting_id'],
                'status'=>'DRAFT','gl_posted'=>false];
        },3);
    }

    private function mapped(string $company,string $outlet,string $role):object
    {
        $id=DB::table(self::MAP)->where('company_code',$company)->where('outlet_id',$outlet)
            ->where('role',$role)->where('treasury_key','')->where('is_active',true)->value('v11_coa_id');
        if (!$id)throw new InvalidArgumentException('Mapping '.$role.' belum lengkap untuk outlet.');
        return $this->account($company,(string)$id,$role);
    }

    private function account(string $company,string $id,string $role):object
    {
        if (!isset(self::ROLES[$role]))throw new InvalidArgumentException('Role CoA F11 tidak dikenal.');
        $a=DB::table('finance_v11_company_coas')->where('company_code',$company)->where('id',$id)
            ->where('is_active',true)->where('is_postable',true)->where('is_header',false)
            ->first(['id','code','name','account_type','normal_balance']);
        if (!$a||!in_array((string)$a->account_type,self::ROLES[$role],true)
            ||!in_array((string)$a->normal_balance,['DEBIT','CREDIT'],true))
            throw new InvalidArgumentException('CoA V11 tidak postable/beda PT atau kategori tidak sesuai '.$role.'.');
        return $a;
    }

    private function assertSchema():void
    {
        foreach ([self::MAP,self::EVENTS,'finance_v11_i15_events','finance_v11_company_coas',
            'finance_f03_gp_v11_draft_lines','finance_general_postings','finance_outlet_company_mappings',
            'stk_requests','pur_purchase_orders','fnb_os_purchase_orders','fnb_os_goods_receipts'] as $name) {
            if (!Schema::hasTable($name))throw new InvalidArgumentException('Skema F11 belum siap: '.$name);
        }
    }
}
