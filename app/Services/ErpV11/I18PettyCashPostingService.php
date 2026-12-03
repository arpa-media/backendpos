<?php

namespace App\Services\ErpV11;

use App\Services\Finance\FinanceGeneralPostingService;
use App\Services\Finance\FinanceOutletCashI20Service;
use App\Support\Finance\FinanceScopeResolver;
use App\Support\TransactionDate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** I18: journal staging only; I20 remains the operational cash position source. */
final class I18PettyCashPostingService
{
    public const TYPES = ['TOPUP','EXPENSE'];
    public const ROLES = ['PETTY_CASH','BANK','OTHER_EXPENSE'];
    private const MAPS = 'finance_v11_i18_maps';
    private const EVENTS = 'finance_v11_i18_events';
    private const COUNTS = 'finance_v11_i18_cash_counts';

    public function __construct(
        private readonly I10GeneralPostingBridgeService $bridge,
        private readonly FinanceGeneralPostingService $general,
        private readonly FinanceScopeResolver $scope,
        private readonly FinanceOutletCashI20Service $cash,
    ) {}

    public static function cents(mixed $value): int
    {
        $v = trim((string)$value);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $v))
            throw new InvalidArgumentException('Nominal harus non-negatif dengan maksimal 2 desimal.');
        [$whole, $decimal] = array_pad(explode('.', $v, 2),2,'');
        return (int)$whole * 100 + (int)str_pad($decimal,2,'0');
    }
    public static function money(int $c): string
    {
        return ($c<0?'-':'').intdiv(abs($c),100).'.'.str_pad((string)(abs($c)%100),2,'0',STR_PAD_LEFT);
    }
    public static function remaining(int $sourceCents, array $activeCents): int
    {
        $remaining = $sourceCents - array_sum($activeCents);
        if ($remaining < 0) throw new InvalidArgumentException('Alokasi petty cash melewati nilai sumber.');
        return $remaining;
    }

    public function assertReady(): void
    {
        foreach ([self::MAPS,self::EVENTS,self::COUNTS,'finance_outlet_cash_entries_i20',
            'finance_expense_report_items','finance_expense_reports','finance_general_postings',
            'finance_f03_gp_v11_draft_lines','finance_v11_company_coas',
            'finance_petty_cash_balance_requests_i18','outlets'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('I18 belum siap: '.$table);
        }
        if (!Schema::hasColumn('finance_expense_report_items','v11_coa_id'))
            throw new InvalidArgumentException('Migration F12-B CoA Expense belum tersedia.');
    }
    public function assertLegacyExpenseAllowed(string $itemId): void
    {
        if (!Schema::hasTable(self::EVENTS)) return;
        if (DB::table(self::EVENTS)->where('source_type','EXPENSE')->where('reference_id',$itemId)->exists())
            throw new InvalidArgumentException('Expense sudah mempunyai histori I18. Proses melalui General Posting V11, bukan auto-post legacy.');
    }
    public function assertExpenseMutable(string $itemId): void
    {
        $this->assertLegacyExpenseAllowed($itemId);
    }
    private function source(string $type,string $reference): array
    {
        $this->assertReady();
        if (!in_array($type,self::TYPES,true)) throw new InvalidArgumentException('Jenis transaksi Petty Cash tidak dikenal.');
        if ($type==='TOPUP') {
            $row=DB::table('finance_outlet_cash_entries_i20 as e')
                ->join('finance_petty_cash_balance_requests_i18 as r','r.id','=','e.request_id')
                ->where('e.id',$reference)->where('e.entry_type','PETTY_CASH_TOPUP')
                ->first(['e.id','e.outlet_id','e.company_code','e.business_date','e.amount',
                    'e.request_id','e.entry_key','e.created_at','e.journal_status','r.status as request_status']);
            if (!$row || $row->request_status!=='FULFILLED' || !$row->request_id)
                throw new InvalidArgumentException('Top-up harus merupakan pencairan I20 yang FULFILLED.');
            if (DB::table('finance_general_postings')->where('source_identity',(string)$row->id)
                ->where('source_code','PETTY_CASH_TOPUP')->exists())
                throw new InvalidArgumentException('Top-up sudah mempunyai General Posting legacy.');
            if (!in_array(strtoupper((string)$row->journal_status),['','NOT_POSTED'],true))
                throw new InvalidArgumentException('Top-up sudah masuk tahap jurnal dari alur lain.');
            $extra=['request_id'=>(string)$row->request_id,'entry_key'=>(string)$row->entry_key];
        } else {
            $row=DB::table('finance_expense_report_items as i')
                ->join('finance_expense_reports as r','r.id','=','i.report_id')
                ->where('i.id',$reference)
                ->first(['i.id','i.description','i.amount','i.marking','i.general_posting_id','i.v11_coa_id',
                    'i.coa_code','i.updated_at','r.id as report_id','r.outlet_id','r.company_code','r.business_date']);
            if (!$row) throw new InvalidArgumentException('Expense item tidak ditemukan.');
            if ($row->general_posting_id || DB::table('finance_general_postings')
                ->where('source_key','PETTY_CASH_EXPENSE_ITEM:'.$reference)->exists())
                throw new InvalidArgumentException('Expense sudah mempunyai jurnal legacy. Jangan membuat jurnal kedua.');
            $extra=['report_id'=>(string)$row->report_id,'description'=>(string)$row->description,
                'v11_coa_id'=>(string)($row->v11_coa_id ?? ''),
                'original_coa'=>(string)$row->coa_code,'updated_at'=>(string)$row->updated_at];
        }
        $outlet=(string)$row->outlet_id;
        $company=strtoupper((string)$row->company_code);
        $resolved=$this->scope->resolve($company,$outlet);
        if (strtoupper((string)$resolved['company_code'])!==$company)
            throw new InvalidArgumentException('PT outlet berubah; sumber perlu direview.');
        $total=self::cents((string)$row->amount);
        if ($total<=0) throw new InvalidArgumentException('Nominal sumber harus positif.');
        $base=['type'=>$type,'reference_id'=>$reference,'company_code'=>$company,'outlet_id'=>$outlet,
            'business_date'=>(string)$row->business_date,'source_amount'=>self::money($total)]+$extra;
        return $base;
    }
    private function fingerprint(array $source): string
    {
        return hash('sha256',json_encode($source,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }
    private function activeAmount(string $type,string $reference): int
    {
        $rows=DB::table(self::EVENTS)->where('source_type',$type)->where('reference_id',$reference)
            ->whereIn('status',['DRAFT','POSTED','REVERSED'])->pluck('amount');
        $cents=[];
        foreach ($rows as $v) $cents[]=self::cents((string)$v);
        return array_sum($cents);
    }
    private function account(string $company,string $outlet,string $role): string
    {
        $id=DB::table(self::MAPS)->where('company_code',$company)->where('outlet_id',$outlet)
            ->where('role',$role)->where('is_active',true)->value('v11_coa_id');
        if (!$id) throw new InvalidArgumentException('Mapping '.$role.' belum tersedia untuk outlet/PT.');
        return (string)$id;
    }
    private function expenseAccount(array $source,?string $chosen): string
    {
        $id=trim((string)$chosen);
        if ($id==='')$id=$this->account($source['company_code'],$source['outlet_id'],'OTHER_EXPENSE');
        $coa=DB::table('finance_v11_company_coas')->where('company_code',$source['company_code'])
            ->where('id',$id)->where('is_active',true)->where('is_postable',true)
            ->where('is_header',false)->first(['account_type','normal_balance']);
        $type=strtoupper((string)($coa->account_type??''));
        if (!in_array($type,['EXPENSE','OTHER_EXPENSE','COGS'],true))
            throw new InvalidArgumentException('Akun final harus bertipe biaya.');
        if (!in_array((string)($coa->normal_balance??''),['DEBIT','CREDIT'],true))
            throw new InvalidArgumentException('Saldo normal CoA V11 tidak sah.');
        return $id;
    }
    private function mappedAccount(string $sourceCompany,string $outlet,string $role): string
    {
        $id=$this->account($sourceCompany,$outlet,$role);
        $type=strtoupper((string)DB::table('finance_v11_company_coas')->where('company_code',$sourceCompany)
            ->where('id',$id)->where('is_active',true)->where('is_postable',true)->value('account_type'));
        if (!in_array($type,['ASSET','CURRENT_ASSET'],true))
            throw new InvalidArgumentException('Mapping '.$role.' wajib akun aset kas/bank.');
        return $id;
    }
    private function lines(array $s,int $amount,?string $expenseCoa): array
    {
        $cash=$this->mappedAccount($s['company_code'],$s['outlet_id'],'PETTY_CASH');
        if ($s['type']==='TOPUP') {
            $bank=$this->mappedAccount($s['company_code'],$s['outlet_id'],'BANK');
            if ($cash===$bank)throw new InvalidArgumentException('Bank dan Kas Kecil tidak boleh memakai akun sama.');
            return [
                ['v11_coa_id'=>$cash,'debit'=>self::money($amount),'credit'=>'0','description'=>'Modal/top-up petty cash'],
                ['v11_coa_id'=>$bank,'debit'=>'0','credit'=>self::money($amount),'description'=>'Transfer bank petty cash'],
            ];
        }
        $expense=$this->expenseAccount($s,$expenseCoa);
        if ($cash===$expense)throw new InvalidArgumentException('Akun biaya dan petty cash tidak boleh sama.');
        return [
            ['v11_coa_id'=>$expense,'debit'=>self::money($amount),'credit'=>'0','description'=>'Expense · '.mb_substr((string)$s['description'],0,100)],
            ['v11_coa_id'=>$cash,'debit'=>'0','credit'=>self::money($amount),'description'=>'Pengurangan kas kecil'],
        ];
    }
    public function maps(string $company,string $outlet):array
    {
        $this->assertReady();$this->scope->resolve($company,$outlet);
        return ['accounts'=>DB::table('finance_v11_company_coas')->where('company_code',$company)
                ->where('is_active',true)->where('is_postable',true)->where('is_header',false)
                ->orderBy('code')->get(['id','code','name','account_type','normal_balance']),
            'mapping'=>DB::table(self::MAPS)->where('company_code',$company)->where('outlet_id',$outlet)
                ->orderBy('role')->get(),'roles'=>self::ROLES];
    }
    public function saveMap(string $company,string $outlet,string $role,string $id,?string $actor):array
    {
        $this->assertReady();$this->scope->resolve($company,$outlet);
        if (!in_array($role,self::ROLES,true))throw new InvalidArgumentException('Role akun tidak dikenal.');
        $s=['company_code'=>$company,'outlet_id'=>$outlet];
        if ($role==='OTHER_EXPENSE')$this->expenseAccount($s,$id);
        else $this->mappedAccountValidate($company,$id);
        $key=hash('sha256',implode('|',[$company,$outlet,$role]));
        return DB::transaction(function()use($key,$company,$outlet,$role,$id,$actor):array{
            $old=DB::table(self::MAPS)->where('mapping_key',$key)->lockForUpdate()->first();
            if ($old && $old->v11_coa_id!==$id && DB::table(self::EVENTS)
                ->where('company_code',$company)->where('outlet_id',$outlet)
                ->whereIn('status',['DRAFT','POSTED'])->exists())
                throw new InvalidArgumentException('Ada jurnal aktif. Perubahan mapping memerlukan cutover Finance.');
            DB::table(self::MAPS)->updateOrInsert(['mapping_key'=>$key],[
                'id'=>$old->id??(string)Str::ulid(),'company_code'=>$company,'outlet_id'=>$outlet,
                'role'=>$role,'v11_coa_id'=>$id,'is_active'=>true,
                'updated_by_user_id'=>$actor,'created_at'=>$old->created_at??now(),'updated_at'=>now(),
            ]);
            return ['role'=>$role,'v11_coa_id'=>$id];
        },3);
    }
    private function mappedAccountValidate(string $company,string $id):void
    {
        $type=strtoupper((string)DB::table('finance_v11_company_coas')->where('company_code',$company)
            ->where('id',$id)->where('is_active',true)->where('is_postable',true)->value('account_type'));
        if (!in_array($type,['ASSET','CURRENT_ASSET'],true))
            throw new InvalidArgumentException('Akun kas/bank V11 wajib aset aktif postable milik PT.');
    }
    public function preview(string $type,string $reference,string $amount,?string $chosen=null):array
    {
        $s=$this->source($type,$reference);
        $c=self::cents($amount);
        if ($c<=0)throw new InvalidArgumentException('Nominal harus lebih besar dari nol.');
        if ($type==='EXPENSE' && $c!==self::cents($s['source_amount']))
            throw new InvalidArgumentException('Expense item harus diakui penuh. Partial settlement dibuat melalui item terpisah.');
        $rem=self::remaining(self::cents($s['source_amount']),[$this->activeAmount($type,$reference)]);
        if ($c>$rem)throw new InvalidArgumentException('Nilai melebihi outstanding sumber setelah draft/posted.');
        $expense=$type==='EXPENSE'?$this->expenseAccount($s,$chosen ?: ($s['v11_coa_id']??null)):null;
        $journal=$this->lines($s,$c,$expense);
        app(\App\Services\Finance\FinanceF03V11GpDraftSnapshotService::class)
            ->prepare($s['company_code'],$journal);
        return ['source'=>$s,'amount'=>self::money($c),'outstanding'=>self::money($rem),
            'expense_coa_id'=>$expense,'lines'=>$journal,'marking'=>'MARKING',
            'source_fingerprint'=>$this->fingerprint($s)];
    }
    public function stage(string $type,string $reference,string $amount,?string $chosen,string $bankRef,
        string $reason,UploadedFile $evidence,?string $actor):array
    {
        if (mb_strlen(trim($reason))<10)throw new InvalidArgumentException('Alasan review Finance minimal 10 karakter.');
        if ($type==='TOPUP' && mb_strlen(trim($bankRef))<8)
            throw new InvalidArgumentException('Referensi transfer bank top-up minimal 8 karakter.');
        $proofHash=hash_file('sha256',$evidence->getRealPath());
        $path='';
        try {
            return DB::transaction(function()use($type,$reference,$amount,$chosen,$bankRef,$reason,$evidence,$actor,$proofHash,&$path):array{
                // A shared outlet row serializes staged tranches across requests, including first insert.
                $raw=$this->source($type,$reference);
                DB::table('outlets')->where('id',$raw['outlet_id'])->lockForUpdate()->first(['id']);
                $p=$this->preview($type,$reference,$amount,$chosen);
                $s=$p['source'];
                $prior=DB::table(self::EVENTS)->where('source_type',$type)
                    ->where('reference_id',$reference)->lockForUpdate()->get();
                if ($type==='TOPUP' && DB::table(self::EVENTS)->where('company_code',$s['company_code'])
                    ->where('source_type','TOPUP')->where('bank_reference',trim($bankRef))
                    ->whereIn('status',['DRAFT','POSTED','REVERSED'])->exists())
                    throw new InvalidArgumentException('Referensi transfer bank sudah dipakai oleh draft atau jurnal lain dalam PT ini.');
                // A never-posted cancelled draft may be recreated; audit history is never deleted.
                $key=hash('sha256',implode('|',[$type,$reference,trim($bankRef),(string)$prior->count()]));
                if (DB::table(self::EVENTS)->where('event_key',$key)->exists())
                    throw new InvalidArgumentException('ID alokasi pernah digunakan. Periksa histori.');
                $path=$evidence->store('erp-v11/i18/'.strtolower($s['company_code']).'/'.$s['outlet_id'],'local');
                if (!$path)throw new InvalidArgumentException('Bukti gagal disimpan pada storage privat.');
                if (!in_array($s['company_code'],['BKJB','MDMF'],true))
                    throw new InvalidArgumentException('PT APB belum mendapat sertifikasi writer V11.');
                $id=(string)Str::ulid();
                $identity='ERP_F12B_PETTY:'.$type.':'.$id;
                $stage=$this->general->stageNativeV11System([
                    'source_key'=>'ERP11:'.$s['company_code'].':'.$s['outlet_id'].':PETTY_CASH:'.hash('sha256',$identity),
                    'source_code'=>'ERP11_PETTY_CASH','source_module'=>'PETTY_CASH',
                    'source_identity'=>$identity,
                    'company_code'=>$s['company_code'],'outlet_id'=>$s['outlet_id'],
                    'business_date'=>$s['business_date'],'journal_date'=>$s['business_date'],
                    'marking'=>'MARKING','reference_no'=>$reference,
                    'description'=>'Petty Cash · '.$type.' · '.$reference,
                    'metadata'=>['i18_event_id'=>$id,'source_fingerprint'=>$p['source_fingerprint'],
                        'bank_reference'=>$type==='TOPUP'?trim($bankRef):null,'gl_posted'=>false],
                ],$p['lines'],$actor);
                if (($stage['status']??'')!=='DRAFT')throw new InvalidArgumentException('General Posting tidak berstatus DRAFT.');
                DB::table(self::EVENTS)->insert([
                    'id'=>$id,'source_type'=>$type,'reference_id'=>$reference,'event_key'=>$key,
                    'company_code'=>$s['company_code'],'outlet_id'=>$s['outlet_id'],'business_date'=>$s['business_date'],
                    'amount'=>$p['amount'],'marking'=>'MARKING','status'=>'DRAFT',
                    'source_fingerprint'=>$p['source_fingerprint'],
                    'source_snapshot'=>json_encode(['source'=>$s,'lines'=>$p['lines']],JSON_THROW_ON_ERROR),
                    'expense_coa_id'=>$p['expense_coa_id'],'bank_reference'=>$type==='TOPUP'?trim($bankRef):null,
                    'evidence_path'=>$path,'evidence_sha256'=>$proofHash,'review_reason'=>trim($reason),
                    'general_posting_id'=>$stage['general_posting_id'],
                    'created_by_user_id'=>$actor,'created_at'=>now(),'updated_at'=>now(),
                ]);
                return ['event_id'=>$id,'general_posting_id'=>$stage['general_posting_id'],
                    'status'=>'DRAFT','source'=>$s,'amount'=>$p['amount']];
            },3);
        } catch (\Throwable $error) {
            if ($path!=='')Storage::disk('local')->delete($path);
            throw $error;
        }
    }
    private function byPosting(object $g,bool $lock=false):?object
    {
        if (!Schema::hasTable(self::EVENTS))return null;
        $q=DB::table(self::EVENTS)->where('general_posting_id',$g->id);
        return ($lock?$q->lockForUpdate():$q)->first();
    }
    private function assertUnchanged(object $g,object $event):void
    {
        $s=$this->source((string)$event->source_type,(string)$event->reference_id);
        if (!hash_equals((string)$event->source_fingerprint,$this->fingerprint($s)))
            throw new InvalidArgumentException('Source Petty Cash berubah setelah DRAFT. Jangan POST sebelum diperiksa.');
        $snap=json_decode((string)$event->source_snapshot,true,512,JSON_THROW_ON_ERROR);
        $expected=$this->bridge->prepare($s['company_code'],$s['outlet_id'],$snap['lines'])['lines'];
        $actual=$this->general->previewOne((string)$g->id)['lines'];
        $normalize=static function(array $rows):array{
            $out=[];
            foreach($rows as $row){$id=(string)$row['account_id'];
                $out[$id][0]=($out[$id][0]??0)+self::cents((string)$row['debit']);
                $out[$id][1]=($out[$id][1]??0)+self::cents((string)$row['credit']);
            }
            ksort($out);return $out;
        };
        if ($normalize($expected)!==$normalize($actual))
            throw new InvalidArgumentException('Nominal/akun kas kecil tidak sesuai bukti sumber. Perbaiki sumber atau batalkan DRAFT.');
        if (!Storage::disk('local')->exists($event->evidence_path) ||
            !hash_equals($event->evidence_sha256,hash('sha256',Storage::disk('local')->get($event->evidence_path))))
            throw new InvalidArgumentException('Bukti tidak ditemukan atau checksum berubah.');
    }
    /**
     * F15-A-HF01 PT-native validation. Unlike assertUnchanged(), this does
     * not translate PT CoA IDs to legacy account IDs or call legacy GL preview.
     * Called by the GP PT writer on the same locked source row.
     */
    public function assertNativePtSnapshotUnchanged(object $g, object $event): void
    {
        if ($event->status !== 'DRAFT'
            || $event->posted_journal_id !== null || $event->reversal_journal_id !== null) {
            throw new InvalidArgumentException('I18 bukan DRAFT bersih dari jurnal legacy.');
        }
        $s = $this->source((string) $event->source_type, (string) $event->reference_id);
        if (!hash_equals((string) $event->source_fingerprint, $this->fingerprint($s))) {
            throw new InvalidArgumentException('Bukti sumber I18 berubah sejak DRAFT.');
        }
        $saved = json_decode((string) $event->source_snapshot, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($saved) || !isset($saved['source'], $saved['lines'])
            || $saved['source'] !== $s) {
            throw new InvalidArgumentException('Snapshot sumber I18 tidak cocok.');
        }
        $expected = $this->lines($s, self::cents((string) $event->amount),
            $event->expense_coa_id ?: null);
        if (count($expected) !== count($saved['lines'])) {
            throw new InvalidArgumentException('Jumlah baris snapshot I18 berubah.');
        }
        $frozen = DB::table('finance_f03_gp_v11_draft_lines')
            ->where('general_posting_id', $g->id)->orderBy('line_no')->get();
        if ($frozen->count() !== count($expected)) {
            throw new InvalidArgumentException('Baris frozen GP I18 tidak sesuai sumber.');
        }
        foreach ($expected as $i => $line) {
            $savedLine = $saved['lines'][$i] ?? [];
            $row = $frozen[$i];
            foreach ([$savedLine, $line] as $sourceLine) {
                if ((string) ($sourceLine['v11_coa_id'] ?? '') !== (string) $row->company_coa_id
                    || self::cents((string) ($sourceLine['debit'] ?? '0')) !== self::cents((string) $row->debit)
                    || self::cents((string) ($sourceLine['credit'] ?? '0')) !== self::cents((string) $row->credit)) {
                    throw new InvalidArgumentException('Akun dan debit/kredit frozen I18 berubah sejak DRAFT.');
                }
            }
        }
        if (!$event->evidence_path || !$event->evidence_sha256
            || !Storage::disk('local')->exists((string) $event->evidence_path)
            || !hash_equals((string) $event->evidence_sha256,
                hash('sha256', Storage::disk('local')->get((string) $event->evidence_path)))) {
            throw new InvalidArgumentException('Bukti I18 tidak ditemukan atau checksum berbeda.');
        }
    }
    public function beforeGeneralPost(object $g):void
    {
        $e=$this->byPosting($g,true);if(!$e)return;
        if (!in_array($e->status,['DRAFT','REVERSED'],true))throw new InvalidArgumentException('Petty Cash hanya bisa POST sebagai draft yang valid.');
        $this->assertUnchanged($g,$e);
    }
    public function afterGeneralPost(object $g,string $journalId,?string $actor):void
    {
        $e=$this->byPosting($g,true);if(!$e)return;
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'POSTED',
            'posted_journal_id'=>$journalId,'reversal_journal_id'=>null,'updated_at'=>now()]);
    }
    public function beforeGeneralReopen(object $g):void
    {
        $e=$this->byPosting($g,true);if(!$e)return;
        if ($e->status!=='POSTED')throw new InvalidArgumentException('Hanya Petty Cash POSTED yang bisa direversal.');
    }
    public function afterGeneralReopen(object $g,string $reversalId,?string $actor):void
    {
        $e=$this->byPosting($g,true);if(!$e)return;
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'REVERSED',
            'reversal_journal_id'=>$reversalId,'updated_at'=>now()]);
    }
    public function beforeGeneralDelete(object $g):void
    {
        $e=$this->byPosting($g,true);if(!$e)return;
        if ($e->status!=='DRAFT'||$e->posted_journal_id||$e->reversal_journal_id)
            throw new InvalidArgumentException('Histori posted Petty Cash tidak boleh dihapus. Gunakan reversal.');
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'CANCELLED',
            'general_posting_id'=>null,'updated_at'=>now()]);
    }
    public function listing(string $company,array $allowedIds,?string $outlet,int $limit=30):array
    {
        $this->assertReady();
        $ids=array_values(array_unique(array_filter(array_map('strval',$allowedIds))));
        if ($outlet && !in_array($outlet,$ids,true))return ['sources'=>[],'events'=>[],'outlets'=>[]];
        if ($outlet)$ids=[$outlet];
        if (!$ids)return ['sources'=>[],'events'=>[],'outlets'=>[]];
        $outlets=DB::table('finance_outlet_company_mappings as m')
            ->join('outlets as o','o.id','=','m.outlet_id')
            ->where('m.company_code',$company)->where('m.is_active',true)->whereIn('m.outlet_id',$ids)
            ->orderBy('o.name')->get(['o.id','o.code','o.name'])->unique('id')->values();
        $ids=$outlets->pluck('id')->map(fn($x)=>(string)$x)->all();
        if (!$ids)return ['sources'=>[],'events'=>[],'outlets'=>[]];
        $topups=DB::table('finance_outlet_cash_entries_i20 as e')
            ->join('finance_petty_cash_balance_requests_i18 as r','r.id','=','e.request_id')
            ->whereIn('e.outlet_id',$ids)->where('e.company_code',$company)
            ->where('e.entry_type','PETTY_CASH_TOPUP')->where('r.status','FULFILLED')
            ->orderByDesc('e.created_at')->limit($limit)->get(['e.id','e.outlet_id','e.business_date','e.amount'])
            ->map(fn($r)=>['type'=>'TOPUP','id'=>(string)$r->id,'outlet_id'=>(string)$r->outlet_id,
                'business_date'=>(string)$r->business_date,'amount'=>(string)$r->amount]);
        $expenses=DB::table('finance_expense_report_items as i')
            ->join('finance_expense_reports as r','r.id','=','i.report_id')
            ->whereIn('r.outlet_id',$ids)->where('r.company_code',$company)
            ->orderByDesc('r.business_date')->limit($limit)->get(['i.id','r.outlet_id','r.business_date','i.amount'])
            ->map(fn($r)=>['type'=>'EXPENSE','id'=>(string)$r->id,'outlet_id'=>(string)$r->outlet_id,
                'business_date'=>(string)$r->business_date,'amount'=>(string)$r->amount]);
        $events=DB::table(self::EVENTS)->where('company_code',$company)->whereIn('outlet_id',$ids)
            ->orderByDesc('created_at')->limit($limit)->get();
        return ['sources'=>$topups->concat($expenses)->values()->all(),'events'=>$events,
            'outlets'=>$outlets];
    }
    public function position(string $company,string $outlet,string $date):array
    {
        $this->assertReady();$this->scope->resolve($company,$outlet);
        $operational=$this->cash->one($outlet,$date);
        $rows=DB::table(self::EVENTS)->where('company_code',$company)->where('outlet_id',$outlet)
            ->where('status','POSTED')->where('business_date','<=',$date)
            ->get(['source_type','amount']);
        $topup=0;$spent=0;
        foreach($rows as $row){if($row->source_type==='TOPUP')$topup+=self::cents($row->amount);
            else $spent+=self::cents($row->amount);}
        return ['company_code'=>$company,'outlet_id'=>$outlet,'business_date'=>$date,
            'operational_balance'=>$operational['petty_cash_balance'],
            'v11_posted_topup'=>self::money($topup),'v11_posted_expense'=>self::money($spent),
            'v11_net_movement'=>self::money($topup-$spent),
            'opening_balance'=>$operational['opening_balance']??0,
            'note'=>'Saldo operational I20 mencakup sumber legacy; pergerakan V11 hanya untuk audit, bukan saldo total GL.'];
    }
    public function countCash(string $company,string $outlet,string $date,string $physical,string $note,?string $actor):array
    {
        if (mb_strlen(trim($note))<10)throw new InvalidArgumentException('Alasan penghitungan fisik minimal 10 karakter.');
        $outletRow=DB::table('outlets')->where('id',$outlet)->first(['timezone']);
        if (!$outletRow) throw new InvalidArgumentException('Outlet tidak ditemukan.');
        $tz=TransactionDate::normalizeTimezone((string)($outletRow->timezone??''),TransactionDate::appTimezone());
        if ($date>TransactionDate::businessTodayDateString($tz))
            throw new InvalidArgumentException('Cash Count tidak boleh memakai business date mendatang.');
        $position=$this->position($company,$outlet,$date);
        $phys=self::cents($physical);$oper=(int)round(((float)$position['operational_balance'])*100);
        $id=(string)Str::ulid();
        DB::table(self::COUNTS)->insert(['id'=>$id,'company_code'=>$company,'outlet_id'=>$outlet,
            'business_date'=>$date,'physical_cash'=>self::money($phys),
            'operational_balance'=>self::money($oper),'difference'=>self::money($phys-$oper),
            'review_note'=>trim($note),'created_by_user_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
        return ['id'=>$id,'difference'=>self::money($phys-$oper)]+$position;
    }
}
