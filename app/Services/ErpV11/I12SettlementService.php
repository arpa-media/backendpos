<?php

namespace App\Services\ErpV11;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * ERP V11 I12. Settlement consumes I11 posted A/R, NEVER creates revenue.
 * All GL entries are staged through the I10/FinanceGeneralPostingService bridge.
 * Existing legacy settlement batches remain untouched and inaccessible from this service.
 */
final class I12SettlementService
{
    private const BATCH = 'finance_v11_i12_settlements';
    private const ITEMS = 'finance_v11_i12_settlement_allocations';

    public function __construct(private readonly I10GeneralPostingBridgeService $general) {}

    public function assertReady(): void
    {
        foreach ([self::BATCH,self::ITEMS,'finance_v11_i11_sales_recon_links',
            'finance_v11_coa_mappings','finance_v11_i10_coa_gl_bridges','finance_settlement_mappings'] as $table) {
            if (! Schema::hasTable($table)) throw new InvalidArgumentException("I12 needs {$table}; apply I08–I12 migrations first.");
        }
        $this->general->assertReady();
    }

    public static function cents(mixed $amount, bool $allowZero = false): int
    {
        if (!is_int($amount) && !is_float($amount) && !is_string($amount)) throw new InvalidArgumentException('Nominal tidak valid.');
        $value = trim((string)$amount);
        if (!preg_match('/^\d{1,11}(?:\.\d{1,2})?$/D', $value)) throw new InvalidArgumentException('Nominal harus angka nonnegatif maksimal dua desimal.');
        [$whole,$frac] = array_pad(explode('.', $value, 2),2,'');
        $cents = ((int)$whole * 100) + (int)str_pad($frac,2,'0');
        if (!$allowZero && $cents === 0) throw new InvalidArgumentException('Nominal harus lebih besar dari nol.');
        return $cents;
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100,2,'.','');
    }

    private function mappedCoa(string $company, string $outlet, string $payment, string $role): string
    {
        $key = I09CompanyCoaMappingService::mappingKey($company,$outlet,$payment,$role);
        $row = DB::table('finance_v11_coa_mappings as m')
            ->join('finance_v11_company_coas as c','c.id','=','m.coa_id')
            ->join('finance_v11_i10_coa_gl_bridges as b','b.v11_coa_id','=','c.id')
            ->join('finance_chart_of_accounts as l','l.id','=','b.legacy_coa_id')
            ->where('m.mapping_key',$key)->where('m.mapping_type',$role)
            ->where('m.company_code',$company)->where('m.outlet_id',$outlet)
            ->where('m.payment_method_id',$payment)->where('m.is_active',true)
            ->where('c.company_code',$company)->where('c.is_active',true)
            ->where('c.is_postable',true)->where('c.is_header',false)
            ->where('b.company_code',$company)->where('b.is_active',true)
            ->where('l.is_active',true)->where('l.is_postable',true)
            ->first(['c.id as coa_id','c.code as v11_code','l.code as gl_code']);
        if (!$row || (string)$row->v11_code !== (string)$row->gl_code) {
            throw new InvalidArgumentException("Mapping {$role} dan crosswalk I10 untuk {$company}/{$outlet}/{$payment} belum valid.");
        }
        return (string)$row->coa_id;
    }

    private function sourceQuery(array $allowedOutlets)
    {
        return DB::table('finance_reconciliation_payment_allocations as a')
            ->join('finance_reconciliation_payments as p','p.id','=','a.reconciliation_payment_id')
            ->join('finance_reconciliations as r','r.id','=','a.reconciliation_id')
            ->join('finance_v11_i11_sales_recon_links as l',function($j): void {
                $j->on('l.reconciliation_id','=','r.id')->on('l.marking','=','a.marking')
                    ->on('l.reconciliation_version','=','r.posting_version');
            })
            ->join('finance_general_postings as g','g.id','=','l.general_posting_id')
            ->join('finance_journal_entries as j','j.id','=','l.posted_journal_id')
            ->where('r.status','POSTED')->where('g.status','POSTED')->where('j.status','POSTED')
            ->whereNull('j.reversal_journal_id')
            ->where('a.effective_actual_amount','>',0)
            ->whereNotNull('p.payment_method_id')
            ->whereColumn('g.outlet_id','r.outlet_id')
            ->whereColumn('g.company_code','r.company_code')
            ->whereColumn('g.business_date','r.business_date')
            ->whereColumn('g.marking','a.marking')
            ->whereIn('r.outlet_id',$allowedOutlets ?: ['__none__']);
    }

    private function sourceRow(string $allocationId, array $allowedOutlets, bool $lock=false): object
    {
        $q = $this->sourceQuery($allowedOutlets)->where('a.id',$allocationId)
            ->select(['a.id as allocation_id','a.effective_actual_amount','a.marking',
                'p.payment_method_id','p.payment_method_name',
                'r.id as reconciliation_id','r.reconciliation_no','r.posting_version',
                'r.company_code','r.outlet_id','r.business_date',
                'l.posted_journal_id','l.general_posting_id','l.source_fingerprint as link_fingerprint']);
        if ($lock) $q->lockForUpdate();
        $row=$q->first();
        if (!$row) throw new InvalidArgumentException('Source I11 belum POSTED, sudah direversal, tidak ditemukan, atau di luar scope outlet.');
        return $row;
    }

    private function legacyGuard(object $source): void
    {
        // ERP-FZ08:CROSS-ENGINE-RESERVATION — never mix a F07 draft and legacy I12 for the same allocation.
        if (Schema::hasTable('finance_f07_settlement_draft_allocations')) {
            $activeF07 = DB::table('finance_f07_settlement_draft_allocations as a')
                ->join(self::BATCH.' as b','b.id','=','a.settlement_id')
                ->where('a.reconciliation_allocation_id',$source->allocation_id)
                ->whereIn('b.status',['DRAFT','POSTED'])->exists();
            if ($activeF07) throw new InvalidArgumentException('Alokasi piutang sudah dipakai Settlement F07. Jangan mencampur dua engine settlement.');
        }
        if (!Schema::hasTable('finance_settlement_sources') || !Schema::hasTable('finance_settlements')) return;
        $legacy=DB::table('finance_settlement_sources as s')
            ->leftJoin('finance_settlements as t',function($j):void{
                $j->on('t.settlement_source_id','=','s.id')->whereIn('t.status',['DRAFT','POSTED']);
            })
            ->where('s.reconciliation_allocation_id',$source->allocation_id)
            ->where(function($q):void{ $q->whereNotNull('t.id'); })
            ->exists();
        if ($legacy) throw new InvalidArgumentException('Source mempunyai settlement legacy aktif. Selesaikan reversal/rekonsiliasi legacy; tidak boleh mencampur engine settlement.');
        if (Schema::hasTable('finance_settlement_bulk_items')) {
            $bulk=DB::table('finance_settlement_sources as s')
                ->join('finance_settlement_bulk_items as bi','bi.settlement_source_id','=','s.id')
                ->join('finance_settlement_batches as b','b.id','=','bi.batch_id')
                ->where('s.reconciliation_allocation_id',$source->allocation_id)
                ->whereIn('b.status',['DRAFT','POSTED'])->exists();
            if ($bulk) throw new InvalidArgumentException('Source masih digunakan Bulk Settlement legacy.');
        }
    }

    private function availableCents(object $source): int
    {
        $base=self::cents((string)$source->effective_actual_amount);
        $used=DB::table(self::ITEMS.' as a')
            ->join(self::BATCH.' as b','b.id','=','a.settlement_id')
            ->where('a.reconciliation_allocation_id',$source->allocation_id)
            ->whereIn('b.status',['DRAFT','POSTED'])->sum('a.gross_amount');
        return max(0,$base-self::cents((string)$used,true));
    }

    private function mapping(object $source): object
    {
        $rows=DB::table('finance_settlement_mappings')
            ->where('is_active',true)->where('company_code',$source->company_code)
            ->where('payment_method_id',$source->payment_method_id)
            ->where(function($q)use($source):void{$q->where('outlet_id',$source->outlet_id)->orWhereNull('outlet_id');})
            ->whereIn('marking',[$source->marking,'ALL'])->get();
        $rows=$rows->sortByDesc(function($r)use($source){
            return ((string)$r->outlet_id===(string)$source->outlet_id?2:0) + ((string)$r->marking===(string)$source->marking?1:0);
        });
        $m=$rows->first();
        if (!$m) throw new InvalidArgumentException('Mapping H+N legacy belum ada untuk payment method/PT/outlet ini. Lengkapi Bank Settlement Mapping.');
        return $m;
    }

    public function sources(array $allowedOutlets,array $filters): array
    {
        $this->assertReady();
        $rows=$this->sourceQuery($allowedOutlets)
            ->when($filters['company_code']??null,fn($q,$v)=>$q->where('r.company_code',$v))
            ->when($filters['outlet_id']??null,fn($q,$v)=>$q->where('r.outlet_id',$v))
            ->when($filters['marking']??null,fn($q,$v)=>$q->where('a.marking',$v))
            ->when($filters['date_from']??null,fn($q,$v)=>$q->where('r.business_date','>=',$v))
            ->when($filters['date_to']??null,fn($q,$v)=>$q->where('r.business_date','<=',$v))
            ->orderByDesc('r.business_date')->orderBy('a.id')
            ->limit(100)->get(['a.id as allocation_id','a.effective_actual_amount','a.marking',
                'p.payment_method_id','p.payment_method_name','r.id as reconciliation_id','r.reconciliation_no',
                'r.posting_version','r.company_code','r.outlet_id','r.business_date']);
        $ids=$rows->pluck('allocation_id')->all();
        $reserved=$ids?DB::table(self::ITEMS.' as a')->join(self::BATCH.' as b','b.id','=','a.settlement_id')
            ->whereIn('a.reconciliation_allocation_id',$ids)->whereIn('b.status',['DRAFT','POSTED'])
            ->groupBy('a.reconciliation_allocation_id')
            ->selectRaw('a.reconciliation_allocation_id, SUM(a.gross_amount) as used')->get()->keyBy('reconciliation_allocation_id') : collect();
        return $rows->map(function($r)use($reserved){
            $used=self::cents((string)($reserved[$r->allocation_id]->used??'0'),true);
            $available=max(0,self::cents((string)$r->effective_actual_amount)-$used);
            return [...(array)$r,'used_amount'=>self::money($used),'available_amount'=>self::money($available)];
        })->all();
    }

    private function build(array $requested,string $date,mixed $bankAmount,mixed $mdrAmount,mixed $adminAmount,array $allowedOutlets,bool $lock): array
    {
        $this->assertReady();
        if (!$requested || count($requested)>40) throw new InvalidArgumentException('Pilih 1–40 source settlement.');
        $ids=array_map(fn($i)=>(string)($i['allocation_id']??''),$requested);
        if (count(array_unique($ids)) !== count($ids)) throw new InvalidArgumentException('Source settlement duplikat dalam batch.');
        usort($requested,fn($a,$b)=>strcmp((string)$a['allocation_id'],(string)$b['allocation_id']));
        $selected=[];$gross=0;$group=null;$latestDate='0000-00-00';$freshRecons=[];
        foreach($requested as $item){
            $s=$this->sourceRow((string)$item['allocation_id'],$allowedOutlets,$lock);
            if (!isset($freshRecons[$s->reconciliation_id])) {
                app(\App\Services\Finance\FinancePosFreshnessC03::class)->assertById((string)$s->reconciliation_id,(string)$s->company_code,(string)$s->outlet_id,(string)$s->business_date,(string)$s->link_fingerprint);
                $freshRecons[$s->reconciliation_id]=true;
            }
            $this->legacyGuard($s);
            $key=implode('|',[$s->company_code,$s->outlet_id,$s->payment_method_id,$s->marking]);
            if ($group!==null && $group!==$key) throw new InvalidArgumentException('Bulk Settlement harus satu PT, outlet, payment method, dan marking.');
            $group=$key;
            $mapping=$this->mapping($s);
            $expected=CarbonImmutable::parse((string)$s->business_date)->addDays((int)$mapping->settlement_days)->toDateString();
            if ($date<$expected) throw new InvalidArgumentException("Tanggal settlement lebih awal dari {$expected} (H+{$mapping->settlement_days}).");
            if ($latestDate < $s->business_date) $latestDate=(string)$s->business_date;
            $amount=self::cents($item['amount']);
            $available=$this->availableCents($s);
            if($amount>$available) throw new InvalidArgumentException('Jumlah melebihi outstanding source '.(string)$s->reconciliation_no.'. Refresh sebelum menyimpan.');
            $coa=$this->mappedCoa((string)$s->company_code,(string)$s->outlet_id,(string)$s->payment_method_id,'PAYMENT_RECEIVABLE');
            $selected[]=['source'=>$s,'amount'=>$amount,'receivable_coa_id'=>$coa];
            $gross+=$amount;
        }
        $first=$selected[0]['source'];
        $legacyMapping=$this->mapping($first);
        $company=(string)$first->company_code;$outlet=(string)$first->outlet_id;$payment=(string)$first->payment_method_id;
        $bankCoa=$this->mappedCoa($company,$outlet,$payment,'PAYMENT_BANK');
        // H+N mapping must refer to the SAME bank account as PT-specific I09/I10 bridge.
        $bankLegacy=DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)
            ->where('v11_coa_id',$bankCoa)->where('is_active',true)->value('legacy_coa_id');
        if ((string)$bankLegacy !== (string)$legacyMapping->bank_account_id) {
            throw new InvalidArgumentException('Bank legacy H+N tidak sama dengan mapping PAYMENT_BANK CoA PT. Koreksi mapping sebelum settlement.');
        }
        $mdrCoa=$mdrAmount!==null && self::cents($mdrAmount,true)>0 ? $this->mappedCoa($company,$outlet,$payment,'PAYMENT_MDR_EXPENSE') : null;
        $adminCoa=$adminAmount!==null && self::cents($adminAmount,true)>0 ? $this->mappedCoa($company,$outlet,$payment,'PAYMENT_ADMIN_FEE') : null;
        if ($mdrAmount===null) {
            $mdr=(int)round($gross*(float)$legacyMapping->mdr_rate/100)+(self::cents((string)$legacyMapping->mdr_fixed,true));
        } else $mdr=self::cents($mdrAmount,true);
        if ($adminAmount===null) {
            $admin=(int)round($gross*(float)$legacyMapping->admin_fee_rate/100)+(self::cents((string)$legacyMapping->admin_fee_fixed,true));
        } else $admin=self::cents($adminAmount,true);
        if($mdr>0 && !$mdrCoa)$mdrCoa=$this->mappedCoa($company,$outlet,$payment,'PAYMENT_MDR_EXPENSE');
        if($admin>0 && !$adminCoa)$adminCoa=$this->mappedCoa($company,$outlet,$payment,'PAYMENT_ADMIN_FEE');
        if($mdr>0 && $legacyMapping->mdr_expense_account_id) {
            $legacyMdr=DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)
                ->where('v11_coa_id',$mdrCoa)->where('is_active',true)->value('legacy_coa_id');
            if ((string)$legacyMdr !== (string)$legacyMapping->mdr_expense_account_id) {
                throw new InvalidArgumentException('Akun MDR legacy H+N dan CoA MDR V11 tidak cocok.');
            }
        }
        if($admin>0 && $legacyMapping->admin_fee_expense_account_id) {
            $legacyAdmin=DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)
                ->where('v11_coa_id',$adminCoa)->where('is_active',true)->value('legacy_coa_id');
            if ((string)$legacyAdmin !== (string)$legacyMapping->admin_fee_expense_account_id) {
                throw new InvalidArgumentException('Akun Admin Fee legacy H+N dan CoA Admin V11 tidak cocok.');
            }
        }
        $bank=$bankAmount===null ? $gross-$mdr-$admin : self::cents($bankAmount,true);
        if($bank<0 || $bank+$mdr+$admin!==$gross) throw new InvalidArgumentException('Bank masuk + MDR + admin harus tepat sama dengan piutang bruto.');
        $lines=[];$summary=[];
        if ($bank>0) $lines[]=['v11_coa_id'=>$bankCoa,'debit'=>self::money($bank),'credit'=>'0.00','description'=>'Settlement bank · '.$first->payment_method_name];
        if ($mdr>0) $lines[]=['v11_coa_id'=>$mdrCoa,'debit'=>self::money($mdr),'credit'=>'0.00','description'=>'Biaya MDR · '.$first->payment_method_name];
        if ($admin>0) $lines[]=['v11_coa_id'=>$adminCoa,'debit'=>self::money($admin),'credit'=>'0.00','description'=>'Biaya admin · '.$first->payment_method_name];
        foreach($selected as $source){
            $s=$source['source'];
            $lines[]=['v11_coa_id'=>$source['receivable_coa_id'],'debit'=>'0.00','credit'=>self::money($source['amount']),
                'description'=>'Pelunasan piutang · '.(string)$s->reconciliation_no.' · '.(string)$s->business_date];
            $summary[]=['allocation_id'=>(string)$s->allocation_id,'reconciliation_id'=>(string)$s->reconciliation_id,
                'source_journal_id'=>(string)$s->posted_journal_id,'source_version'=>(int)$s->posting_version,
                'business_date'=>(string)$s->business_date,'payment_name'=>(string)$s->payment_method_name,
                'receivable_coa_id'=>$source['receivable_coa_id'],'gross'=>self::money($source['amount'])];
        }
        if(count($lines)<2)throw new InvalidArgumentException('Baris settlement tidak lengkap.');
        $this->general->prepare($company,$outlet,$lines);
        return ['company_code'=>$company,'outlet_id'=>$outlet,'payment_method_id'=>$payment,
            'marking'=>(string)$first->marking,'settlement_date'=>$date,'latest_business_date'=>$latestDate,
            'bank_coa_id'=>$bankCoa,'mdr_coa_id'=>$mdrCoa,'admin_coa_id'=>$adminCoa,
            'gross_amount'=>self::money($gross),'bank_amount'=>self::money($bank),
            'mdr_amount'=>self::money($mdr),'admin_amount'=>self::money($admin),
            'sources'=>$summary,'lines'=>$lines,'balanced'=>true];
    }

    public function preview(array $input,array $allowedOutlets): array
    {
        return $this->build($input['items'],$input['settlement_date'],
            $input['bank_amount']??null,$input['mdr_amount']??null,$input['admin_amount']??null,$allowedOutlets,false);
    }

    public function stage(array $input,array $allowedOutlets,?string $actor,?string $attachmentPath): array
    {
        return DB::transaction(function()use($input,$allowedOutlets,$actor,$attachmentPath):array{
            $built=$this->build($input['items'],$input['settlement_date'],
                $input['bank_amount']??null,$input['mdr_amount']??null,$input['admin_amount']??null,$allowedOutlets,true);
            $id=(string)Str::ulid();
            DB::table(self::BATCH)->insert([
                'id'=>$id,'company_code'=>$built['company_code'],'outlet_id'=>$built['outlet_id'],
                'payment_method_id'=>$built['payment_method_id'],'marking'=>$built['marking'],
                'settlement_date'=>$built['settlement_date'],'latest_business_date'=>$built['latest_business_date'],
                'status'=>'DRAFT','gross_amount'=>$built['gross_amount'],'bank_amount'=>$built['bank_amount'],
                'mdr_amount'=>$built['mdr_amount'],'admin_amount'=>$built['admin_amount'],
                'bank_reference'=>$input['bank_reference']??null,'attachment_path'=>$attachmentPath,
                'note'=>$input['note']??null,'created_by_user_id'=>$actor,'updated_by_user_id'=>$actor,
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            foreach($built['sources'] as $source){
                DB::table(self::ITEMS)->insert([
                    'id'=>(string)Str::ulid(),'settlement_id'=>$id,
                    'reconciliation_id'=>$source['reconciliation_id'],
                    'reconciliation_allocation_id'=>$source['allocation_id'],
                    'reconciliation_version'=>$source['source_version'],
                    'source_journal_id'=>$source['source_journal_id'],
                    'receivable_coa_id'=>$source['receivable_coa_id'],
                    'business_date'=>$source['business_date'],'gross_amount'=>$source['gross'],
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
            }
            $posting=$this->general->stage([
                'company_code'=>$built['company_code'],'outlet_id'=>$built['outlet_id'],
                'source_module'=>'SETTLEMENT','source_identity'=>'I12:'.$id,
                'journal_date'=>$built['settlement_date'],'business_date'=>$built['settlement_date'],
                'marking'=>$built['marking'],'reference_no'=>'SET-V11-'.substr($id,-12),
                'description'=>'Settlement piutang H+N · '.$built['company_code'].' · '.$built['marking'],
                'lines'=>$built['lines'],
            ],$actor);
            $gp=(string)($posting['general_posting_id']??'');
            if($gp==='')throw new InvalidArgumentException('Gagal membuat General Posting DRAFT melalui I10.');
            DB::table(self::BATCH)->where('id',$id)->update(['general_posting_id'=>$gp,'updated_at'=>now()]);
            return ['id'=>$id,'general_posting_id'=>$gp,'status'=>'DRAFT','gross_amount'=>$built['gross_amount'],
                'bank_amount'=>$built['bank_amount'],'mdr_amount'=>$built['mdr_amount'],'admin_amount'=>$built['admin_amount']];
        },3);
    }

    public function batches(array $allowedOutlets,array $filters): array
    {
        $this->assertReady();
        return DB::table(self::BATCH.' as b')->leftJoin('finance_general_postings as g','g.id','=','b.general_posting_id')
            ->whereIn('b.outlet_id',$allowedOutlets?:['__none__'])
            ->when($filters['company_code']??null,fn($q,$v)=>$q->where('b.company_code',$v))
            ->when($filters['outlet_id']??null,fn($q,$v)=>$q->where('b.outlet_id',$v))
            ->orderByDesc('b.created_at')->limit(80)
            ->get(['b.*','g.posting_no','g.source_fingerprint','g.status as general_status'])->map(fn($r)=>(array)$r)->all();
    }

    public function details(string $id,array $allowedOutlets): array
    {
        $this->assertReady();
        $row=DB::table(self::BATCH)->where('id',$id)->whereIn('outlet_id',$allowedOutlets?:['__none__'])->first();
        if(!$row)throw new InvalidArgumentException('Settlement tidak ditemukan atau di luar scope.');
        return ['batch'=>(array)$row,'items'=>DB::table(self::ITEMS)->where('settlement_id',$id)->get()->map(fn($r)=>(array)$r)->all()];
    }

    private function rowForGeneral(object $g,bool $lock=false): ?object
    {
        if ((string)$g->source_code!=='ERP11_SETTLEMENT')return null;
        if(!Schema::hasTable(self::BATCH))return null;
        $q=DB::table(self::BATCH)->where('general_posting_id',$g->id);
        return $lock?$q->lockForUpdate()->first():$q->first();
    }

    public function beforeGeneralPost(object $g): void
    {
        $batch=$this->rowForGeneral($g,true);
        if (!$batch) {
            if ((string)$g->source_code==='ERP11_SETTLEMENT') {
                throw new InvalidArgumentException('Posting SETTLEMENT V11 tanpa lineage I12 tidak boleh dipost. Gunakan Bank Settlement V11.');
            }
            return;
        }
        if($batch->status!=='DRAFT' || $batch->posted_journal_id || (int)$g->posting_version!==0) {
            throw new InvalidArgumentException('Settlement pernah dibukukan atau direversal. Buat draft settlement baru setelah reversal.');
        }
        if (!trim((string)$batch->bank_reference) && !trim((string)$batch->attachment_path)) {
            throw new InvalidArgumentException('Referensi mutasi bank atau lampiran bukti settlement wajib ada sebelum POST.');
        }
        if ((string)$g->company_code!==(string)$batch->company_code || (string)$g->outlet_id!==(string)$batch->outlet_id
            || (string)$g->marking!==(string)$batch->marking || (string)$g->business_date!==(string)$batch->settlement_date
            || (string)$g->journal_date!==(string)$batch->settlement_date) {
            throw new InvalidArgumentException('Dimensi PT/outlet/business date/marking jurnal Settlement berubah.');
        }
        $items=DB::table(self::ITEMS)->where('settlement_id',$batch->id)->orderBy('reconciliation_allocation_id')->get();
        $sum=0; foreach($items as $item)$sum+=self::cents((string)$item->gross_amount);
        if ($sum!==self::cents((string)$batch->gross_amount))throw new InvalidArgumentException('Gross Settlement tidak sesuai total alokasi piutang.');
        $allowed=[$batch->outlet_id]; $freshRecons=[];
        foreach($items as $item){
            $s=$this->sourceRow((string)$item->reconciliation_allocation_id,$allowed,true);
            if (!isset($freshRecons[$s->reconciliation_id])) {
                app(\App\Services\Finance\FinancePosFreshnessC03::class)->assertById((string)$s->reconciliation_id,(string)$s->company_code,(string)$s->outlet_id,(string)$s->business_date,(string)$s->link_fingerprint);
                $freshRecons[$s->reconciliation_id]=true;
            }
            $this->legacyGuard($s);
            $m=$this->mapping($s);
            $expectedDate=CarbonImmutable::parse((string)$s->business_date)->addDays((int)$m->settlement_days)->toDateString();
            if ((string)$batch->settlement_date < $expectedDate) {
                throw new InvalidArgumentException('Tanggal H+N berubah setelah draft dibuat. Refresh mapping dan buat draft baru.');
            }
            if ((int)$s->posting_version!==(int)$item->reconciliation_version
                || (string)$s->posted_journal_id!==(string)$item->source_journal_id) {
                throw new InvalidArgumentException('Source I11 berubah atau sudah direversal.');
            }
        }
        // The already staged amounts are reserved. Check sources/CoA without treating own reservation as new availability.
        $expectedCredit=[];
        foreach($items as $item){
            $s=$this->sourceRow((string)$item->reconciliation_allocation_id,$allowed,true);
            $mapped=$this->mappedCoa((string)$batch->company_code,(string)$batch->outlet_id,(string)$batch->payment_method_id,'PAYMENT_RECEIVABLE');
            if((string)$mapped!==(string)$item->receivable_coa_id)throw new InvalidArgumentException('Mapping CoA piutang berubah sejak draft Settlement.');
            $expectedCredit[(string)$mapped]=($expectedCredit[(string)$mapped]??0)+self::cents((string)$item->gross_amount);
        }
        $bankCoa=$this->mappedCoa((string)$batch->company_code,(string)$batch->outlet_id,(string)$batch->payment_method_id,'PAYMENT_BANK');
        $mdrCoa=self::cents((string)$batch->mdr_amount,true)>0?$this->mappedCoa((string)$batch->company_code,(string)$batch->outlet_id,(string)$batch->payment_method_id,'PAYMENT_MDR_EXPENSE'):null;
        $adminCoa=self::cents((string)$batch->admin_amount,true)>0?$this->mappedCoa((string)$batch->company_code,(string)$batch->outlet_id,(string)$batch->payment_method_id,'PAYMENT_ADMIN_FEE'):null;
        $expected=[];
        foreach([[$bankCoa,$batch->bank_amount],[$mdrCoa,$batch->mdr_amount],[$adminCoa,$batch->admin_amount]] as [$coa,$amount]){
            if($coa && self::cents((string)$amount,true)>0)$expected[$coa]=($expected[$coa]??0)+self::cents((string)$amount,true);
        }
        foreach($expectedCredit as $coa=>$amount)$expected[$coa]=($expected[$coa]??0)-$amount;
        $meta=json_decode((string)$g->metadata,true)?:[];
        $declared=(array)($meta['v11_i10']['v11_lines']??[]);
        $lines=(array)($meta['snapshot_lines']??[]);
        if(!$lines || count($lines)!==count($declared))throw new InvalidArgumentException('Settlement GP snapshot invalid.');
        $actual=[];
        foreach($lines as $i=>$line){
            $coa=(string)($declared[$i]['v11_coa_id']??'');
            if($coa==='')throw new InvalidArgumentException('Mapping baris Settlement hilang.');
            $actual[$coa]=($actual[$coa]??0)+self::cents((string)($line['debit']??0),true)-self::cents((string)($line['credit']??0),true);
        }
        ksort($expected);ksort($actual);
        if($actual!==$expected)throw new InvalidArgumentException('Baris draft General Posting tidak lagi sesuai Bank + MDR + Admin − piutang.');
    }

    public function afterGeneralPost(object $g,string $journalId,?string $actor): void
    {
        $batch=$this->rowForGeneral($g,true);
        if(!$batch)return;
        DB::table(self::BATCH)->where('id',$batch->id)->update([
            'status'=>'POSTED','posted_journal_id'=>$journalId,'updated_by_user_id'=>$actor,'updated_at'=>now(),
        ]);
    }

    public function afterGeneralReopen(object $g,string $reversalId,?string $actor): void
    {
        $batch=$this->rowForGeneral($g,true);
        if(!$batch)return;
        if($batch->status!=='POSTED')throw new InvalidArgumentException('Settlement tidak dalam status POSTED untuk reversal.');
        DB::table(self::BATCH)->where('id',$batch->id)->update([
            'status'=>'REVERSED','reversal_journal_id'=>$reversalId,'updated_by_user_id'=>$actor,'updated_at'=>now(),
        ]);
    }

    public function beforeGeneralDelete(object $g): void
    {
        $batch=$this->rowForGeneral($g,true);
        if(!$batch)return;
        if($batch->status!=='DRAFT' || $batch->posted_journal_id)throw new InvalidArgumentException('Settlement dengan histori tidak boleh dihapus.');
        DB::table(self::BATCH)->where('id',$batch->id)->update(['status'=>'CANCELLED','updated_at'=>now()]);
    }

    public function assertReconciliationReopenAllowed(object $g): void
    {
        if ((string)$g->source_code!=='ERP11_PENJUALAN' || !Schema::hasTable(self::ITEMS))return;
        $blocked=DB::table(self::ITEMS.' as a')->join(self::BATCH.' as b','b.id','=','a.settlement_id')
            ->join('finance_v11_i11_sales_recon_links as l',function($j):void{
                $j->on('l.reconciliation_id','=','a.reconciliation_id');
            })
            ->where('l.general_posting_id',$g->id)
            ->whereIn('b.status',['DRAFT','POSTED'])->exists();
        if($blocked)throw new InvalidArgumentException('Settlement V11 aktif. Hapus draft settlement atau reversal settlement terlebih dahulu.');
    }
}
