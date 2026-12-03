<?php

namespace App\Services\ErpV11;

use App\Services\Finance\FinanceGeneralPostingService;
use App\Support\Finance\FinanceScopeResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * ERP V11 I17: accounting staging only. Physical stock is never modified here.
 * COGS/variance/spoil are mutually exclusive when they overlap the closed COGS period;
 * revenue reclassification can only consume a POSTED I11 revenue journal, not POS gross.
 */
final class I17HppCategoryPostingService
{
    public const TYPES = ['COGS', 'VARIANCE', 'SPOIL', 'RECLASS'];
    public const CATEGORIES = ['BAR', 'KITCHEN', 'SNACK', 'OTHER'];
    public const ROLES = ['INVENTORY', 'COGS_EXPENSE', 'VARIANCE_LOSS', 'VARIANCE_GAIN',
        'SPOIL_EXPENSE', 'REVENUE_GENERAL', 'REVENUE_BAR', 'REVENUE_KITCHEN',
        'REVENUE_SNACK', 'REVENUE_OTHER'];
    private const EVENTS = 'finance_v11_i17_events';
    private const MAPS = 'finance_v11_i17_maps';

    public function __construct(
        private readonly I10GeneralPostingBridgeService $bridge,
        private readonly FinanceGeneralPostingService $general,
        private readonly FinanceScopeResolver $scope,
    ) {}

    public static function cents(mixed $amount, bool $signed = false): int
    {
        $text = trim((string) $amount);
        if (!preg_match('/^(-?)(\d{1,12})(?:\.(\d{1,2}))?$/D', $text, $m)
            || (!$signed && $m[1] === '-')) throw new InvalidArgumentException('Nominal maksimal dua desimal dan harus non-negatif.');
        return ($m[1] === '-' ? -1 : 1) * ((int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0'));
    }
    public static function money(int $value): string
    {
        return ($value < 0 ? '-' : '') . intdiv(abs($value), 100) . '.' . str_pad((string)(abs($value) % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function categoryRole(string $category): string
    {
        if (!in_array($category, self::CATEGORIES, true)) throw new InvalidArgumentException('Kategori reclass tidak dikenal.');
        return 'REVENUE_' . $category;
    }

    public function assertReady(): void
    {
        $this->bridge->assertReady();
        foreach ([self::MAPS, self::EVENTS, 'cogs_calculation_runs', 'cogs_stock_variances',
            'stk_inventory_movements', 'finance_cogs_postings', 'finance_general_postings',
            'finance_general_posting_journals', 'finance_journal_entry_lines',
            'finance_v11_i11_sales_recon_links', 'finance_v11_coa_mappings',
            'finance_outlet_company_mappings', 'outlets'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('ERP V11 I17: migrasi/source belum tersedia: ' . $table);
        }
    }

    public function assertLegacyCogsAllowed(string $runId):void
    {
        if (!Schema::hasTable(self::EVENTS))return;
        if (DB::table(self::EVENTS)->where('source_type','COGS')->where('reference_id',$runId)->exists())
            throw new InvalidArgumentException('COGS telah memiliki histori ERP V11 I17. Jangan mem-posting melalui COGS legacy.');
    }

    public function mapOptions(string $company, string $outlet): array
    {
        $this->assertReady();
        $this->scope->resolve($company, $outlet);
        return ['accounts'=>$this->bridge->options($company)['accounts'],
            'mapping'=>DB::table(self::MAPS)->where('company_code',$company)->where('outlet_id',$outlet)
                ->orderBy('role')->get(), 'roles'=>self::ROLES, 'categories'=>self::CATEGORIES];
    }

    public function saveMap(array $data, ?string $actor): array
    {
        $this->assertReady();
        $company = strtoupper($data['company_code']); $outlet = $data['outlet_id'];
        $role = strtoupper($data['role']); $id = $data['v11_coa_id'];
        if (!in_array($role,self::ROLES,true)) throw new InvalidArgumentException('Role CoA I17 tidak dikenal.');
        $this->scope->resolve($company,$outlet);
        if (!$this->bridge->options($company)['accounts']->contains(fn($c)=>(string)$c->id === $id))
            throw new InvalidArgumentException('CoA tidak postable atau bridge I10 belum cocok dengan PT.');
        $type = strtoupper((string)DB::table('finance_v11_company_coas')->where('company_code',$company)
            ->where('id',$id)->where('is_active',true)->where('is_postable',true)->value('account_type'));
        $allowed = match ($role) {
            'INVENTORY'=>['ASSET'],
            'COGS_EXPENSE'=>['COGS','EXPENSE'],
            'VARIANCE_LOSS','SPOIL_EXPENSE'=>['COGS','EXPENSE','OTHER_EXPENSE'],
            'VARIANCE_GAIN'=>['INCOME','OTHER_INCOME','REVENUE','EXPENSE','COGS'],
            default=>['REVENUE','INCOME','SALES'],
        };
        if (!in_array($type,$allowed,true)) throw new InvalidArgumentException('Account type tidak sesuai role ' . $role);
        return DB::transaction(function () use ($company,$outlet,$role,$id,$actor) {
            $key=hash('sha256',implode('|',[$company,$outlet,$role]));
            $old=DB::table(self::MAPS)->where('mapping_key',$key)->lockForUpdate()->first();
            if ($old && $old->v11_coa_id !== $id && DB::table(self::EVENTS)->where('company_code',$company)
                ->where('outlet_id',$outlet)->whereIn('status',['DRAFT','POSTED'])->exists())
                throw new InvalidArgumentException('Mapping digunakan pada jurnal aktif. Gunakan prosedur cutover Finance.');
            DB::table(self::MAPS)->updateOrInsert(['mapping_key'=>$key], [
                'id'=>$old->id ?? (string)Str::ulid(), 'company_code'=>$company,'outlet_id'=>$outlet,
                'role'=>$role,'v11_coa_id'=>$id,'is_active'=>true,'updated_by_user_id'=>$actor,
                'created_at'=>$old->created_at ?? now(),'updated_at'=>now(),
            ]);
            return ['mapping_key'=>$key,'role'=>$role,'v11_coa_id'=>$id];
        },3);
    }

    private function account(string $company,string $outlet,string $role): string
    {
        $row=DB::table(self::MAPS)->where('company_code',$company)->where('outlet_id',$outlet)
            ->where('role',$role)->where('is_active',true)->first();
        if (!$row) throw new InvalidArgumentException("Mapping {$role} belum tersedia untuk PT/outlet.");
        return app(\App\Services\ErpRaV1\I14bControlledConsumerCoaService::class)
            ->resolve($company, 'COGS', $outlet, $role, (string)$row->v11_coa_id);
    }

    private function closedRun(string $outlet,string $from,string $to): bool
    {
        return DB::table('cogs_calculation_runs')->where('outlet_id',$outlet)->where('status','closed')
            ->where('period_from','<=',$to)->where('period_to','>=',$from)->exists();
    }

    private function activeValuationEvent(string $outlet,string $from,string $to): bool
    {
        return DB::table(self::EVENTS)->where('outlet_id',$outlet)->whereIn('source_type',['COGS','VARIANCE','SPOIL'])
            ->whereIn('status',['DRAFT','POSTED'])->whereBetween('business_date',[$from,$to])->exists();
    }

    private function source(string $type,string $reference,array $input=[],bool $nativeV11=false): array
    {
        if (!in_array($type,self::TYPES,true)) throw new InvalidArgumentException('Jenis sumber I17 tidak dikenal.');
        if ($nativeV11) {
            // F10 source validation uses true V11 CoA; the I10 legacy bridge
            // must not be a prerequisite for reviewing inventory valuation.
            if ($type === 'RECLASS') throw new InvalidArgumentException('Revenue reclass memerlukan jurnal I11 POSTED yang belum tersertifikasi.');
            foreach ([self::EVENTS, 'cogs_calculation_runs', 'cogs_stock_variances',
                'stk_inventory_movements', 'finance_cogs_postings', 'finance_general_postings',
                'stk_stock_opnames', 'finance_outlet_company_mappings'] as $table) {
                if (!Schema::hasTable($table)) throw new InvalidArgumentException('Skema valuasi sumber belum siap: '.$table);
            }
        } else {
            $this->assertReady();
        }
        if ($type === 'COGS') {
            $r=DB::table('cogs_calculation_runs')->where('id',$reference)->first();
            if (!$r || $r->status !== 'closed' || !$r->closed_at)
                throw new InvalidArgumentException('COGS Calculation belum CLOSED.');
            if ((int)$r->attention_count !== 0 || (int)$r->data_quality_score < 100 ||
                self::cents((string)$r->reconciliation_difference,true) !== 0)
                throw new InvalidArgumentException('COGS belum clean: quality/attention/selisih harus diselesaikan.');
            $value=self::cents((string)$r->final_cogs_value);
            if ($value<=0) throw new InvalidArgumentException('Final COGS harus positif.');
            if (DB::table('finance_cogs_postings')->where('cogs_calculation_run_id',$r->id)->exists())
                throw new InvalidArgumentException('Run mempunyai histori COGS posting legacy. Lakukan audit/migrasi histori terlebih dahulu.');
            // Do not count a separately posted variance/spoil again in an aggregate COGS run.
            if (DB::table(self::EVENTS)->where('outlet_id',$r->outlet_id)
                ->whereIn('source_type',['VARIANCE','SPOIL'])->whereIn('status',['DRAFT','POSTED'])
                ->whereBetween('business_date',[$r->period_from,$r->period_to])->exists())
                throw new InvalidArgumentException('Periode telah mempunyai variance/spoil I17 aktif. Audit overlap valuasi dahulu.');
            if (DB::table(self::EVENTS.' as e')->join('cogs_calculation_runs as other','other.id','=','e.reference_id')
                ->where('e.source_type','COGS')->where('e.outlet_id',$r->outlet_id)
                ->whereIn('e.status',['DRAFT','POSTED'])->where('other.id','<>',$r->id)
                ->where('other.period_from','<=',$r->period_to)->where('other.period_to','>=',$r->period_from)->exists())
                throw new InvalidArgumentException('Periode COGS overlap dengan jurnal V11 aktif. Selesaikan double count sebelum posting.');
            $s=['type'=>$type,'reference_id'=>$reference,'outlet_id'=>(string)$r->outlet_id,
                'business_date'=>(string)$r->period_to,'period_from'=>(string)$r->period_from,
                'value'=>self::money($value),'source_fingerprint'=>(string)$r->source_fingerprint,
                'quality_score'=>(int)$r->data_quality_score,'closed_at'=>(string)$r->closed_at];
        } elseif ($type === 'VARIANCE') {
            $r=DB::table('cogs_stock_variances')->where('id',$reference)->first();
            if (!$r || $r->status !== 'submitted' || !$r->submitted_at ||
                (int)$r->open_exception_count>0 || (int)$r->zero_cost_sku_count>0 ||
                (int)$r->missing_opening_sku_count>0 || (int)$r->uncounted_movement_sku_count>0)
                throw new InvalidArgumentException('Variance bukan sumber submitted canonical yang clean.');
            $meta=json_decode((string)$r->metadata,true) ?: [];
            if (($meta['engine']??'') !== \App\Services\Cogs\CanonicalStockVarianceLedgerService::ENGINE_VERSION)
                throw new InvalidArgumentException('Variance harus berasal dari perhitungan canonical terbaru. Rebuild sebelum posting.');
            if (!DB::table('stk_stock_opnames')->where('id',$r->stock_opname_id)->where('status','submitted')->exists())
                throw new InvalidArgumentException('Stock Opname induk sudah berubah.');
            if ($this->closedRun((string)$r->outlet_id,(string)$r->variance_date,(string)$r->variance_date))
                throw new InvalidArgumentException('Variance sudah berada pada periode COGS CLOSED. Periksa apakah termasuk final COGS.');
            $short=self::cents((string)$r->shortage_value); $surplus=self::cents((string)$r->surplus_value);
            if ($short+$surplus<=0) throw new InvalidArgumentException('Variance tidak mempunyai nominal.');
            $s=['type'=>$type,'reference_id'=>$reference,'outlet_id'=>(string)$r->outlet_id,
                'business_date'=>(string)$r->variance_date,'shortage'=>self::money($short),
                'surplus'=>self::money($surplus),'source_fingerprint'=>(string)$r->source_fingerprint,
                'stock_opname_id'=>(string)$r->stock_opname_id,'submitted_at'=>(string)$r->submitted_at];
        } elseif ($type === 'SPOIL') {
            $r=DB::table('stk_inventory_movements')->where('id',$reference)->first();
            if (!$r || !in_array(strtolower((string)$r->movement_type),['spoil','stock_spoil','spoilage','wastage'],true)
                || (float)$r->quantity>=0 || (float)$r->total_cost==0)
                throw new InvalidArgumentException('SPOIL hanya dari stock movement negatif yang sudah memiliki valuation.');
            if ($this->closedRun((string)$r->outlet_id,(string)$r->business_date,(string)$r->business_date))
                throw new InvalidArgumentException('SPOIL berada pada periode COGS CLOSED; risiko double expense.');
            // The stock movement's reference_id may be NULL. Never turn NULL into
            // a wildcard `LIKE '%%'` that would falsely match every historical posting.
            $movementRef=trim((string)($r->reference_id??''));
            if ($movementRef!=='' && DB::table('finance_general_postings')
                ->where('source_key','like','%'.$movementRef.'%')
                ->whereIn('status',['DRAFT','POSTED'])->exists())
                throw new InvalidArgumentException('Pergerakan SPOIL telah terkait posting existing; audit lebih lanjut.');
            $value=self::cents(ltrim((string)$r->total_cost,'-'));
            if (!$value) throw new InvalidArgumentException('Valuasi spoil nol.');
            $s=['type'=>$type,'reference_id'=>$reference,'outlet_id'=>(string)$r->outlet_id,
                'business_date'=>(string)$r->business_date,'value'=>self::money($value),
                'movement_type'=>(string)$r->movement_type,'reference_type'=>(string)$r->reference_type,
                'movement_reference'=>(string)$r->reference_id,'reference_line'=>(string)$r->reference_line_id,
                'sku_id'=>(string)$r->sku_id,'quantity'=>(string)$r->quantity,
                'source_total_cost'=>(string)$r->total_cost];
        } else {
            $link=DB::table('finance_v11_i11_sales_recon_links')->where('id',$reference)->first();
            if (!$link) throw new InvalidArgumentException('Gunakan ID link jurnal I11 yang sudah POSTED.');
            $g=DB::table('finance_general_postings')->where('id',$link->general_posting_id)->first();
            if (!$g || $g->status!=='POSTED' || !str_starts_with((string)$g->source_key,'ERP11:') ||
                $g->marking!==$link->marking)
                throw new InvalidArgumentException('Sumber reclass belum POSTED atau marking tidak sesuai I11.');
            $company=(string)$g->company_code; $outlet=(string)$g->outlet_id;
            $roleKey=I09CompanyCoaMappingService::mappingKey($company,$outlet,null,'SALES_REVENUE');
            $mapped=DB::table('finance_v11_coa_mappings')->where('mapping_key',$roleKey)->where('is_active',true)->first();
            if (!$mapped) throw new InvalidArgumentException('Mapping SALES_REVENUE I09 tidak tersedia.');
            $bridge=DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)
                ->where('v11_coa_id',$mapped->coa_id)->where('is_active',true)->first();
            if (!$bridge) throw new InvalidArgumentException('Bridge GL Pendapatan I11 tidak tersedia.');
            $journal=DB::table('finance_general_posting_journals')->where('general_posting_id',$g->id)
                ->whereNull('reversal_journal_id')->orderByDesc('posting_version')->first();
            if (!$journal) throw new InvalidArgumentException('Jurnal pendapatan I11 tidak aktif.');
            $revenue=DB::table('finance_journal_entry_lines')->where('journal_entry_id',$journal->journal_entry_id)
                ->where('account_id',$bridge->legacy_coa_id)->sum('credit');
            $debit=DB::table('finance_journal_entry_lines')->where('journal_entry_id',$journal->journal_entry_id)
                ->where('account_id',$bridge->legacy_coa_id)->sum('debit');
            $value=self::cents((string)$revenue)-self::cents((string)$debit);
            if ($value<=0) throw new InvalidArgumentException('Tidak ditemukan pendapatan umum aktif dari jurnal I11.');
            $s=['type'=>$type,'reference_id'=>$reference,'outlet_id'=>$outlet,
                'business_date'=>(string)$g->business_date,'marking'=>(string)$link->marking,
                'reconciliation_id'=>(string)$link->reconciliation_id,
                'source_gp_id'=>(string)$g->id,'source_journal_id'=>(string)$journal->journal_entry_id,
                'source_account_id'=>(string)$bridge->legacy_coa_id,'revenue'=>self::money($value)];
        }
        $s['company_code']=$this->scope->resolve(null,$s['outlet_id'])['company_code'];
        // Hash fixed source-only fields, never transient current time or user notes.
        return $s;
    }

    public function inspect(string $type,string $reference): array
    {
        return $this->source($type,$reference);
    }

    public function inspectNative(string $type,string $reference): array
    {
        return $this->source($type,$reference,[],true);
    }

    private function allocation(array $source,array $input): array
    {
        if ($source['type']!=='RECLASS') return [];
        $raw=$input['allocations']??[];
        if (!is_array($raw)||count($raw)<1||count($raw)>4)
            throw new InvalidArgumentException('Alokasi category Bar/Kitchen/Snack/Other diperlukan (maksimum 4).');
        $alloc=[];$sum=0;
        foreach ($raw as $item) {
            $key=strtoupper((string)($item['category']??'')); self::categoryRole($key);
            if (isset($alloc[$key]))throw new InvalidArgumentException('Kategori pendapatan duplikat.');
            $value=self::cents($item['amount']??'0');
            if ($value<=0) throw new InvalidArgumentException('Nominal kategori harus positif.');
            $alloc[$key]=self::money($value);$sum+=$value;
        }
        if ($sum!==self::cents($source['revenue']))
            throw new InvalidArgumentException('Alokasi kategori harus persis sama dengan pendapatan net I11 yang POSTED. Tidak boleh membuat penjualan baru.');
        ksort($alloc);return $alloc;
    }

    private function journal(array $s,array $alloc): array
    {
        $c=$s['company_code'];$o=$s['outlet_id'];$rows=[];
        $add=function(string $role,int $d,int $cr,string $label)use(&$rows,$c,$o):void{
            if ($d===0&&$cr===0)return;
            $rows[]=['v11_coa_id'=>$this->account($c,$o,$role),'debit'=>self::money($d),
                'credit'=>self::money($cr),'description'=>$label];
        };
        switch($s['type']) {
            case 'COGS':
                $amount=self::cents($s['value']);
                $add('COGS_EXPENSE',$amount,0,'HPP final · '.$s['reference_id']);
                $add('INVENTORY',0,$amount,'Pengurangan persediaan dari HPP final');break;
            case 'VARIANCE':
                $short=self::cents($s['shortage']);$gain=self::cents($s['surplus']);
                $add('VARIANCE_LOSS',$short,0,'Stock Opname · selisih kurang');
                $add('INVENTORY',0,$short,'Persediaan · shortage');
                $add('INVENTORY',$gain,0,'Persediaan · surplus');
                $add('VARIANCE_GAIN',0,$gain,'Stock Opname · selisih lebih');break;
            case 'SPOIL':
                $amount=self::cents($s['value']);
                $add('SPOIL_EXPENSE',$amount,0,'Biaya spoil dari stock ledger');
                $add('INVENTORY',0,$amount,'Persediaan rusak / spoil');break;
            case 'RECLASS':
                $amount=self::cents($s['revenue']);
                $sourceAccount=$this->account($c,$o,'REVENUE_GENERAL');
                $bridge=$this->bridge->prepare($c,$o,[
                    ['v11_coa_id'=>$sourceAccount,'debit'=>self::money($amount),'credit'=>'0','description'=>'Reclass pendapatan umum'],
                    ['v11_coa_id'=>$sourceAccount,'debit'=>'0','credit'=>self::money($amount),'description'=>'Validasi mapping'],
                ]);
                if ((string)$bridge['lines'][0]['account_id']!==$s['source_account_id'])
                    throw new InvalidArgumentException('Mapping REVENUE_GENERAL berubah dari CoA yang benar-benar digunakan I11.');
                $add('REVENUE_GENERAL',$amount,0,'Reclass dari pendapatan umum I11');
                foreach($alloc as $category=>$money)
                    $add(self::categoryRole($category),0,self::cents($money),'Pendapatan kategori '.$category);
                break;
        }
        if (count($rows)<2) throw new InvalidArgumentException('Jurnal tidak memiliki dua sisi.');
        // Contra categories must never net out within the same CoA. VARIANCE may
        // correctly use INVENTORY on both sides, but its loss/gain accounts differ.
        $roles=match($s['type']){
            'COGS'=>['INVENTORY','COGS_EXPENSE'],
            'SPOIL'=>['INVENTORY','SPOIL_EXPENSE'],
            'VARIANCE'=>array_values(array_filter([
                'INVENTORY',self::cents($s['shortage'])>0?'VARIANCE_LOSS':null,
                self::cents($s['surplus'])>0?'VARIANCE_GAIN':null])),
            'RECLASS'=>array_merge(['REVENUE_GENERAL'],array_map(self::categoryRole(...),array_keys($alloc))),
        };
        $ids=array_map(fn($role)=>$this->account($c,$o,$role),$roles);
        if (count(array_unique($ids))!==count($ids))
            throw new InvalidArgumentException('Akun debit dan kredit tidak boleh sama; bedakan CoA setiap role jurnal.');
        return $rows;
    }

    private function fingerprint(array $source,array $alloc): string
    {
        return hash('sha256',json_encode([$source,$alloc],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    }

    public function preview(string $type,string $reference,array $input=[]): array
    {
        $s=$this->source($type,$reference,$input);
        $alloc=$this->allocation($s,$input);
        $marking=$type==='RECLASS'?$s['marking']:'UNMARKING';
        if ($type==='COGS' && $this->activeValuationEvent($s['outlet_id'],$s['period_from'],$s['business_date']))
            throw new InvalidArgumentException('Sudah ada draft/posted COGS/variance/spoil dalam periode run. Audit dulu.');
        if ($type!=='RECLASS' && $type!=='COGS' && $this->activeValuationEvent($s['outlet_id'],$s['business_date'],$s['business_date']))
            throw new InvalidArgumentException('Ada sumber HPP/variance/spoil aktif pada business date ini. Periksa overlap.');
        $lines=$this->journal($s,$alloc);
        $prepared=$this->bridge->prepare($s['company_code'],$s['outlet_id'],$lines);
        return ['ready'=>true,'source'=>$s,'allocations'=>$alloc,'marking'=>$marking,
            'lines'=>$lines,'total_debit'=>$prepared['total_debit'],'total_credit'=>$prepared['total_credit'],
            'fingerprint'=>$this->fingerprint($s,$alloc)];
    }

    public function stage(string $type,string $reference,array $input,?string $actor): array
    {
        $reason=trim((string)($input['reason']??''));
        if (mb_strlen($reason)<10) throw new InvalidArgumentException('Alasan review Finance minimal 10 karakter.');
        if (empty($input['confirm_source']) || empty($input['confirm_no_duplicate']))
            throw new InvalidArgumentException('Konfirmasi bukti dan jurnal legacy wajib dicentang.');
        if ($type==='RECLASS' && mb_strlen(trim((string)($input['category_evidence_ref']??'')))<10)
            throw new InvalidArgumentException('Nomor bukti allocation category (Bar/Kitchen) minimal 10 karakter.');
        return DB::transaction(function()use($type,$reference,$input,$actor,$reason):array{
            $existing=DB::table(self::EVENTS)->where('source_type',$type)->where('reference_id',$reference)->lockForUpdate()->first();
            if ($existing)throw new InvalidArgumentException('Sumber telah memiliki histori I17 ('.$existing->status.'). Tidak boleh membuat draft duplikat.');
            $p=$this->preview($type,$reference,$input);
            $s=$p['source'];$finger=$p['fingerprint'];
            $stage=$this->bridge->stage(['company_code'=>$s['company_code'],'outlet_id'=>$s['outlet_id'],
                'source_module'=>$type==='RECLASS'?'PENJUALAN':($type==='COGS'?'HPP':'PERSEDIAAN'),
                'source_identity'=>'I17:'.$type.':'.$reference,
                'business_date'=>$s['business_date'],'journal_date'=>$s['business_date'],
                'marking'=>$p['marking'],'reference_no'=>$reference,
                'description'=>'Finance HPP · '.$type.' · '.$reference,'lines'=>$p['lines']],$actor);
            if (($stage['status']??'')!=='DRAFT')throw new InvalidArgumentException('General Posting tidak berstatus DRAFT.');
            $id=(string)Str::ulid();
            DB::table(self::EVENTS)->insert(['id'=>$id,'source_type'=>$type,'reference_id'=>$reference,
                'company_code'=>$s['company_code'],'outlet_id'=>$s['outlet_id'],'business_date'=>$s['business_date'],
                'marking'=>$p['marking'],'status'=>'DRAFT','source_fingerprint'=>$finger,
                'source_snapshot'=>json_encode(['source'=>$s,'allocations'=>$p['allocations'],
                    'category_evidence_ref'=>$input['category_evidence_ref']??null],JSON_THROW_ON_ERROR),
                'general_posting_id'=>$stage['general_posting_id'],'posted_journal_id'=>null,
                'reversal_journal_id'=>null,'review_reason'=>$reason,'created_by_user_id'=>$actor,
                'created_at'=>now(),'updated_at'=>now()]);
            return ['event_id'=>$id,'general_posting_id'=>$stage['general_posting_id'],'status'=>'DRAFT'];
        },3);
    }

    private function byPosting(object $g,bool $lock=false):?object
    {
        if (!Schema::hasTable(self::EVENTS))return null;
        $q=DB::table(self::EVENTS)->where('general_posting_id',$g->id);
        return ($lock?$q->lockForUpdate():$q)->first();
    }
    private function currentAndExpected(object $g,object $event):void
    {
        $snapshot=json_decode((string)$event->source_snapshot,true,512,JSON_THROW_ON_ERROR);
        $s=$this->source($event->source_type,$event->reference_id);
        $alloc=$snapshot['allocations']??[];
        if ($event->source_type==='RECLASS') {
            // Prevalidated allocation was stored as sorted map; recheck exact sum.
            $alloc=$this->allocation($s,['allocations'=>array_map(
                fn($k,$v)=>['category'=>$k,'amount'=>$v],array_keys($alloc),array_values($alloc))]);
        }
        if (!hash_equals((string)$event->source_fingerprint,$this->fingerprint($s,$alloc)))
            throw new InvalidArgumentException('Nilai sumber telah berubah sejak draft. Hentikan POST dan audit ulang.');
        $expected=$this->bridge->prepare($s['company_code'],$s['outlet_id'],$this->journal($s,$alloc))['lines'];
        $actual=$this->general->previewOne((string)$g->id)['lines'];
        $sum=static function(array $lines):array{
            $out=[];
            foreach($lines as $line){$id=(string)$line['account_id'];
                $out[$id][0]=($out[$id][0]??0)+self::cents((string)$line['debit']);
                $out[$id][1]=($out[$id][1]??0)+self::cents((string)$line['credit']);
            }
            ksort($out);return $out;
        };
        if ($sum($expected)!==$sum($actual))
            throw new InvalidArgumentException('Draft telah mengubah nilai atau akun kritis. Koreksi sumber/mapping dan buat draft baru.');
    }
    public function beforeGeneralPost(object $g):void
    {
        $e=$this->byPosting($g,true);if(!$e)return;
        if ($e->status!=='DRAFT')throw new InvalidArgumentException('I17 hanya dapat POST dari DRAFT.');
        $this->currentAndExpected($g,$e);
    }
    public function afterGeneralPost(object $g,string $journalId,?string $actor):void
    {
        $e=$this->byPosting($g,true);if(!$e)return;
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'POSTED','posted_journal_id'=>$journalId,
            'reversal_journal_id'=>null,'updated_at'=>now()]);
    }
    private function assertNotReclassParent(object $g):void
    {
        if (!Schema::hasTable(self::EVENTS) || !Schema::hasTable('finance_v11_i11_sales_recon_links'))return;
        $links=DB::table('finance_v11_i11_sales_recon_links')->where('general_posting_id',$g->id)->pluck('id')->all();
        if ($links && DB::table(self::EVENTS)->where('source_type','RECLASS')
            ->whereIn('reference_id',$links)->whereIn('status',['DRAFT','POSTED'])->exists())
            throw new InvalidArgumentException('Jurnal penjualan I11 memiliki revenue reclassification aktif. Reverse/hapus draft reclass terlebih dahulu.');
    }
    public function beforeGeneralReopen(object $g):void
    {
        $this->assertNotReclassParent($g);
        $e=$this->byPosting($g,true);if(!$e)return;
        if ($e->source_type==='COGS' && DB::table(self::EVENTS)->where('outlet_id',$e->outlet_id)
            ->whereIn('source_type',['VARIANCE','SPOIL'])->whereIn('status',['DRAFT','POSTED'])
            ->where('business_date','<=',$e->business_date)->exists())
            throw new InvalidArgumentException('Ada jurnal stock variance/spoil terkait; reversal harus diaudit.');
        if ($e->source_type==='RECLASS' && DB::table('finance_general_postings')
            ->where('id',json_decode((string)$e->source_snapshot,true)['source']['source_gp_id']??'')
            ->where('status','<>','POSTED')->exists())
            throw new InvalidArgumentException('Sumber penjualan I11 sudah tidak POSTED. Periksa reversal.');
    }
    public function afterGeneralReopen(object $g,string $reversalId,?string $actor):void
    {
        $e=$this->byPosting($g,true);if(!$e)return;
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'REVERSED',
            'reversal_journal_id'=>$reversalId,'updated_at'=>now()]);
    }
    public function beforeGeneralDelete(object $g):void
    {
        $this->assertNotReclassParent($g);
        $e=$this->byPosting($g,true);if(!$e)return;
        if ($e->status!=='DRAFT'||$e->posted_journal_id||$e->reversal_journal_id)
            throw new InvalidArgumentException('Histori I17 tidak dapat dihapus. Gunakan reversal sesuai jurnal.');
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'CANCELLED',
            'general_posting_id'=>null,'updated_at'=>now()]);
    }

    public function listing(string $company,array $allowedIds,?string $outlet,int $limit=30):array
    {
        // Read model is independent from the legacy I10 journal/CoA bridge.
        foreach ([self::EVENTS, 'finance_outlet_company_mappings', 'outlets',
            'cogs_calculation_runs', 'cogs_stock_variances', 'stk_inventory_movements',
            'finance_v11_i11_sales_recon_links', 'finance_general_postings'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('Tabel daftar HPP belum siap: '.$table);
        }
        $ids=array_values(array_unique(array_filter(array_map('strval',$allowedIds))));
        if ($outlet && !in_array($outlet,$ids,true))return ['sources'=>[],'events'=>[],'outlets'=>[]];
        $ids=$outlet?[$outlet]:$ids;
        if (!$ids)return ['sources'=>[],'events'=>[],'outlets'=>[]];
        $today=now('Asia/Jakarta')->toDateString();
        // Pre-filter company/outlet once. Do not do 100+ companyForOutlet() calls
        // while listing the four types of source rows (avoids N+1 loading delay).
        $outlets=DB::table('finance_outlet_company_mappings as m')
            ->join('outlets as o','o.id','=','m.outlet_id')
            ->whereIn('m.outlet_id',$ids)->where('m.company_code',$company)
            ->where('m.is_active',true)
            ->where(function($q)use($today){$q->whereNull('m.effective_from')->orWhereDate('m.effective_from','<=',$today);})
            ->where(function($q)use($today){$q->whereNull('m.effective_to')->orWhereDate('m.effective_to','>=',$today);})
            ->orderBy('o.name')->get(['o.id','o.code','o.name']);
        $outlets=$outlets->unique('id')->values();
        $ids=$outlets->pluck('id')->map(fn($id)=>(string)$id)->all();
        if (!$ids)return ['sources'=>[],'events'=>[],'outlets'=>[]];
        $limit=min(50,max(1,$limit));
        $rows=[];
        foreach([
            ['COGS','cogs_calculation_runs','period_to','final_cogs_value','closed'],
            ['VARIANCE','cogs_stock_variances','variance_date','absolute_variance_value','submitted'],
        ] as [$type,$table,$date,$money,$status]) {
            $result=DB::table($table)->whereIn('outlet_id',$ids)->where('status',$status)
                ->orderByDesc($date)->limit($limit)->get(['id','outlet_id',$date.' as business_date',$money.' as amount']);
            foreach($result as $r)$rows[]=['type'=>$type]+(array)$r;
        }
        $spoil=DB::table('stk_inventory_movements')->whereIn('outlet_id',$ids)
            ->whereIn('movement_type',['spoil','stock_spoil','spoilage','wastage'])->where('quantity','<',0)
            ->orderByDesc('business_date')->limit($limit)->get(['id','outlet_id','business_date','total_cost as amount']);
        foreach($spoil as $r)$rows[]=['type'=>'SPOIL']+(array)$r;
        $reclass=DB::table('finance_v11_i11_sales_recon_links as l')
            ->join('finance_general_postings as g','g.id','=','l.general_posting_id')
            ->whereIn('g.outlet_id',$ids)->where('g.company_code',$company)->where('g.status','POSTED')
            ->orderByDesc('g.business_date')->limit($limit)
            ->get(['l.id','g.outlet_id','g.business_date','g.amount']);
        foreach($reclass as $r)$rows[]=['type'=>'RECLASS']+(array)$r;
        usort($rows,fn($a,$b)=>strcmp((string)$b['business_date'],(string)$a['business_date']));
        $events=DB::table(self::EVENTS)->where('company_code',$company)->whereIn('outlet_id',$ids)
            ->orderByDesc('created_at')->limit($limit)
            ->get(['id','source_type','reference_id','outlet_id','business_date','marking','status','general_posting_id','created_at']);
        return ['sources'=>array_slice($rows,0,100),'events'=>$events,'outlets'=>$outlets];
    }

}
