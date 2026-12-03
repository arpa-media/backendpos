<?php

namespace App\Services\ErpV11;

use App\Services\Finance\FinanceGeneralPostingService;
use App\Support\Finance\FinanceScopeResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * ERP V11 I13: HR frozen data -> Finance PPh21 -> V11 GP DRAFT -> GL,
 * confirmed bank transfer -> V11 GP DRAFT -> GL. No independent ledger.
 */
final class I13PayrollAccrualService
{
    private const ACC='finance_v11_i13_payroll_accruals';
    private const PAY='finance_v11_i13_payroll_payments';
    private const MAP='finance_v11_i13_payroll_maps';
    public const ROLES=['SALARY_EXPENSE','BONUS_EXPENSE','SALARY_PAYABLE','PPH21_PAYABLE','BPJS_EMPLOYEE_PAYABLE','CASHBON_RECEIVABLE','OTHER_DEDUCTION_CLEARING','BANK_PAYMENT'];

    public function __construct(
        private readonly I10GeneralPostingBridgeService $bridge,
        private readonly FinanceGeneralPostingService $general,
        private readonly FinanceScopeResolver $scope,
    ) {}

    public function assertReady(): void
    {
        foreach([self::ACC,self::PAY,self::MAP,'finance_payroll_posting_inbox','finance_payroll_recipient_snapshots','finance_payroll_pph21_lines'] as $table)
            if(!Schema::hasTable($table))throw new InvalidArgumentException("I13 requires {$table}: run migrations.");
        $this->bridge->assertReady();
    }

    public function blocksLegacy(string $id): bool
    {
        if(!Schema::hasTable(self::ACC))return false;
        // Legacy HR batches with an existing accrual/payment remain on legacy for reversal and settlement.
        // New HR batches are V11-only; a V11-linked batch may never mix with legacy.
        $row=DB::table('finance_payroll_posting_inbox')->where('id',$id)->first(['source_system','accrual_journal_id']);
        if(!$row || $row->source_system!=='HR_BACKOFFICE')return false;
        if(DB::table(self::ACC)->where('payroll_posting_id',$id)->exists())return true;
        if($row->accrual_journal_id)return false;
        if(DB::table('finance_payroll_payments')->where('payroll_posting_id',$id)->exists())return false;
        return true;
    }

    public static function cents(mixed $input,bool $allowZero=true):int
    {
        $s=trim((string)$input);
        if(!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$s))throw new InvalidArgumentException('Nominal harus desimal nonnegatif dengan maksimal dua angka di belakang koma.');
        [$a,$b]=array_pad(explode('.',$s,2),2,'');
        $value=(int)$a*100+(int)str_pad($b,2,'0');
        if(!$allowZero && !$value)throw new InvalidArgumentException('Nominal harus lebih dari nol.');
        return $value;
    }
    public static function money(int $value):string{return number_format($value/100,2,'.','');}

    public function list(array $outlets,bool $corporate,array $filters,bool $financeGlobalRead=false):array
    {
        $this->assertReady();
        $q=DB::table('finance_payroll_posting_inbox as p')->leftJoin(self::ACC.' as a','a.payroll_posting_id','=','p.id')
            ->leftJoin('outlets as o','o.id','=','p.outlet_id')
            ->where('p.source_system','HR_BACKOFFICE')
            ->when(!$financeGlobalRead,function($q)use($outlets,$corporate):void {
                $q->where(function($q)use($outlets,$corporate):void {
                    if($outlets)$q->whereIn('p.outlet_id',$outlets);
                    if($corporate){if($outlets)$q->orWhereNull('p.outlet_id');else $q->whereNull('p.outlet_id');}
                    elseif(!$outlets)$q->whereRaw('1=0');
                });
            })
            ->when($filters['company_code']??null,fn($q,$c)=>$q->where('p.company_code',$c))
            ->when($filters['status']??null,fn($q,$v)=>$q->where('p.status',$v))
            ->when($filters['request_type']??null,fn($q,$v)=>$q->where('p.request_type',$v))
            ->when($filters['outlet_id']??null,fn($q,$v)=>$q->where('p.outlet_id',$v))
            ->when($filters['q']??null,function($q,$search):void {
                $term='%'.trim((string)$search).'%';
                $q->where(fn($s)=>$s->where('p.payroll_batch_id','like',$term)
                    ->orWhere('p.reference_no','like',$term)->orWhere('p.description','like',$term));
            })
            ->orderByDesc('p.business_date')->orderByDesc('p.id');
        // Same filters as the table; only approved Finance VIEW endpoints may request global PT visibility.
        $counts=(clone $q)->reorder()->selectRaw("COUNT(*) as total, SUM(CASE WHEN p.request_type = 'PAYROLL' THEN 1 ELSE 0 END) as payroll, SUM(CASE WHEN p.request_type = 'BONUS' THEN 1 ELSE 0 END) as incentive, SUM(CASE WHEN p.status = 'APPROVED' AND a.id IS NULL THEN 1 ELSE 0 END) as ready, SUM(CASE WHEN a.status = 'DRAFT' THEN 1 ELSE 0 END) as gp_draft")->first();
        $p=$q->paginate(min(60,max(10,(int)($filters['per_page']??25))),['p.id','p.source_system','p.request_type','p.payroll_batch_id','p.company_code','p.outlet_id','o.name as outlet_name','p.business_date','p.status','p.gross_pay','p.deductions','p.net_pay','p.paid_total','p.balance_due','p.employee_count','a.status as v11_accrual_status','a.general_posting_id','a.posted_journal_id']);
        return ['items'=>array_map(fn($x)=>(array)$x,$p->items()),'pagination'=>['total'=>$p->total(),'current_page'=>$p->currentPage(),'last_page'=>$p->lastPage()],
            'summary'=>['total'=>(int)($counts->total??0),'payroll'=>(int)($counts->payroll??0),'incentive'=>(int)($counts->incentive??0),'ready'=>(int)($counts->ready??0),'gp_draft'=>(int)($counts->gp_draft??0)]];
    }

    public function options(string $company,?string $outlet):array
    {
        $this->assertReady();
        $this->scope->resolve($company,$outlet);
        $accounts=collect($this->bridge->options($company)['accounts'])->map(static fn($x)=>(array)$x)->all();
        $accountTypes=DB::table('finance_v11_company_coas')->whereIn('id',array_column($accounts,'id'))
            ->get(['id','account_type','normal_balance'])->keyBy('id');
        $accounts=array_map(static function($account)use($accountTypes):array {
            $item=(array)$account;$type=$accountTypes->get($item['id']);
            $item['account_type']=$type?->account_type;
            $item['normal_balance']=$type?->normal_balance;
            return $item;
        },$accounts);
        $maps=DB::table(self::MAP)->where('company_code',$company)->where('is_active',true)
            ->where(function($q)use($outlet):void{
                $q->whereNull('outlet_id');if($outlet)$q->orWhere('outlet_id',$outlet);
            })->get()->map(fn($a)=>(array)$a)->all();
        return ['roles'=>self::ROLES,'accounts'=>$accounts,'mapping'=>$maps,'business_date'=>now('Asia/Makassar')->toDateString()];
    }

    public function upsertMap(array $data,?string $actor):array
    {
        $this->assertReady();
        $company=strtoupper(trim((string)$data['company_code']));
        $outlet=$data['outlet_id']??null;
        $this->scope->resolve($company,$outlet);
        $role=strtoupper(trim((string)$data['role']));
        if(!in_array($role,self::ROLES,true))throw new InvalidArgumentException('Role akun Payroll tidak valid.');
        $id=(string)$data['v11_coa_id'];
        $check=DB::table('finance_v11_i10_coa_gl_bridges as b')
            ->join('finance_v11_company_coas as c','c.id','=','b.v11_coa_id')
            ->join('finance_chart_of_accounts as l','l.id','=','b.legacy_coa_id')
            ->where('b.company_code',$company)->where('b.v11_coa_id',$id)->where('b.is_active',true)
            ->where('c.company_code',$company)->where('c.is_active',true)->where('c.is_postable',true)->where('c.is_header',false)
            ->where('l.is_active',true)->where('l.is_postable',true)->first(['c.code','l.code as legacy_code','l.account_type']);
        if(!$check||(string)$check->code!==(string)$check->legacy_code)throw new InvalidArgumentException('CoA V11/GL bridge belum disetujui atau PT tidak cocok.');
        $type=(string)$check->account_type;
        if (($role==='BANK_PAYMENT'||$role==='CASHBON_RECEIVABLE')&&$type!=='ASSET')
            throw new InvalidArgumentException('Mapping bank/cashbon wajib akun ASSET.');
        if (in_array($role,['SALARY_PAYABLE','PPH21_PAYABLE','BPJS_EMPLOYEE_PAYABLE'],true)&&$type!=='LIABILITY')
            throw new InvalidArgumentException('Mapping hutang gaji/pajak/BPJS wajib akun LIABILITY.');
        if (in_array($role,['SALARY_EXPENSE','BONUS_EXPENSE'],true)&&$type!=='EXPENSE')
            throw new InvalidArgumentException('Mapping beban gaji/bonus wajib akun EXPENSE.');
        if ($role==='OTHER_DEDUCTION_CLEARING'&&!in_array($type,['LIABILITY','ASSET'],true))
            throw new InvalidArgumentException('Clearing potongan lainnya wajib akun LIABILITY atau ASSET, bukan beban/pendapatan.');
        $key=hash('sha256',$company.'|'.($outlet?:'PT').'|'.$role);
        return DB::transaction(function()use($key,$company,$outlet,$role,$id,$actor):array{
            $previous=DB::table(self::MAP)->where('mapping_key',$key)->lockForUpdate()->first();
            // Never silently remap an account with live accrual/payment; use explicit cutover.
            if($previous && $previous->v11_coa_id!==$id && DB::table(self::ACC)->where('company_code',$company)
                ->whereIn('status',['DRAFT','POSTED'])->when($outlet,fn($q)=>$q->where('outlet_id',$outlet))->exists())
                throw new InvalidArgumentException('Mapping akun tidak dapat diganti ketika terdapat draft/posted Payroll V11 aktif.');
            $new=['company_code'=>$company,'outlet_id'=>$outlet,'role'=>$role,'v11_coa_id'=>$id,'is_active'=>true,'updated_by_user_id'=>$actor,'updated_at'=>now()];
            if($previous) DB::table(self::MAP)->where('id',$previous->id)->update($new);
            else DB::table(self::MAP)->insert(['id'=>(string)Str::ulid(),'mapping_key'=>$key,'created_at'=>now()]+$new);
            return ['role'=>$role,'company_code'=>$company,'outlet_id'=>$outlet,'v11_coa_id'=>$id];
        });
    }

    private function coa(string $company,?string $outlet,string $role):string
    {
        $row=DB::table(self::MAP)->where('company_code',$company)->where('role',$role)->where('is_active',true)
            ->where(function($q)use($outlet):void{$q->whereNull('outlet_id');if($outlet)$q->orWhere('outlet_id',$outlet);})
            ->orderByRaw('CASE WHEN outlet_id IS NULL THEN 1 ELSE 0 END')->first();
        if(!$row)throw new InvalidArgumentException("CoA Payroll {$role} tidak terpetakan pada {$company} / ".($outlet?:'PT'));
        return app(\App\Services\ErpRaV1\I14bControlledConsumerCoaService::class)
            ->resolve($company, 'PAYROLL', $outlet ?: '', $role, (string)$row->v11_coa_id);
    }

    private function payroll(string $id,bool $lock=false):object
    {
        $q=DB::table('finance_payroll_posting_inbox')->where('id',$id);
        if($lock)$q->lockForUpdate();
        $p=$q->first();
        if(!$p||$p->source_system!=='HR_BACKOFFICE'||!in_array($p->request_type,['PAYROLL','BONUS'],true))
            throw new InvalidArgumentException('I13 hanya menerima pengajuan Payroll/Bonus resmi dari HR.');
        return $p;
    }

    private function components(object $p):array
    {
        if($p->status!=='APPROVED'&&!in_array($p->status,['ACCRUED','PARTIALLY_PAID','PAID'],true))
            throw new InvalidArgumentException('HR Payroll/Bonus harus sudah di-approve Finance sebelum accrual.');
        $id=(string)$p->id;
        $snap=DB::table('finance_payroll_recipient_snapshots')->where('posting_id',$id)->orderBy('source_line_id')->get();
        if(!$snap->count()||(int)$p->employee_count!==$snap->count())
            throw new InvalidArgumentException('Jumlah snapshot penerima tidak cocok dengan pengajuan HR; minta HR memperbaiki cutoff sebelum posting.');
        $snapshotSum=0;$bpjs=0;
        foreach($snap as $r){
            if((string)$r->source_type!==(string)$p->request_type)throw new InvalidArgumentException('Tipe snapshot penerima tidak sesuai Payroll/Bonus.');
            if(!filter_var($r->email,FILTER_VALIDATE_EMAIL)||!trim((string)$r->bank_name)||!trim((string)$r->bank_account))
                throw new InvalidArgumentException('Email/nama bank/nomor rekening penerima belum lengkap; lengkapi melalui HR sebelum approval.');
            $snapshotSum+=self::cents((string)$r->net_amount);
            $bpjs+=self::cents((string)$r->bpjs_amount);
        }
        $pph=0;
        if($p->request_type==='PAYROLL'){
            $taxLines=DB::table('finance_payroll_pph21_lines')->where('posting_id',$id)->get();
            if($taxLines->count()!==$snap->count())throw new InvalidArgumentException('PPh21 Finance belum lengkap untuk semua slip (nilai nol tetap harus diimpor).');
            $taxSource=$taxLines->pluck('payroll_slip_id')->all();
            if(count(array_unique($taxSource))!==$snap->count() || array_diff($snap->pluck('source_line_id')->all(),$taxSource))
                throw new InvalidArgumentException('Snapshot PPh21 tidak cocok dengan daftar penerima HR.');
            foreach($taxLines as $r)$pph+=self::cents((string)$r->tax_amount);
        }elseif(DB::table('finance_payroll_pph21_lines')->where('posting_id',$id)->exists()){
            throw new InvalidArgumentException('Bonus tidak boleh memuat baris PPh21 Payroll.');
        }
        $gross=self::cents((string)$p->gross_pay);$ded=self::cents((string)$p->deductions);$net=self::cents((string)$p->net_pay);
        if($gross<=0||$net<=0||$gross!==$net+$ded||$snapshotSum!==$net+$pph)
            throw new InvalidArgumentException('Gross, deductions, net dan snapshot HR/PPh21 tidak balance hingga sen.');
        $cashbon=0;
        if($p->request_type==='PAYROLL' && $p->hr_cutoff_id){
            $slips=DB::table('HR_payroll_slips')->where('cutoff_id',$p->hr_cutoff_id)->get(['cashbon']);
            if($slips->count()!==$snap->count())throw new InvalidArgumentException('Slip HR cutoff berubah sejak snapshot penerima dibuat.');
            foreach($slips as $s)$cashbon+=self::cents((string)$s->cashbon);
        }
        $other=$ded-$pph-$bpjs-$cashbon;
        if($other<0)throw new InvalidArgumentException('Potongan BPJS, PPh21 dan Cashbon melebihi total potongan.');
        $parts=['gross'=>$gross,'deductions'=>$ded,'net'=>$net,'pph21'=>$pph,'bpjs_employee'=>$bpjs,'cashbon'=>$cashbon,'other_deductions'=>$other,'recipient_count'=>$snap->count()];
        $fingerprint=hash('sha256',json_encode([$id,$p->source_fingerprint,$p->request_type,$p->company_code,$p->outlet_id,$p->business_date,$parts,
            $snap->map(fn($r)=>[$r->source_line_id,$r->snapshot_hash,$r->net_amount])->all()],JSON_UNESCAPED_SLASHES));
        return $parts+['fingerprint'=>$fingerprint];
    }

    private function accrualLines(object $p,array $v,bool $legacyBridge=true):array
    {
        $company=(string)$p->company_code;$outlet=$p->outlet_id?:null;
        $items=[['role'=>$p->request_type==='BONUS'?'BONUS_EXPENSE':'SALARY_EXPENSE','d'=>$v['gross'],'c'=>0],
                ['role'=>'SALARY_PAYABLE','d'=>0,'c'=>$v['net']],
                ['role'=>'PPH21_PAYABLE','d'=>0,'c'=>$v['pph21']],
                ['role'=>'BPJS_EMPLOYEE_PAYABLE','d'=>0,'c'=>$v['bpjs_employee']],
                ['role'=>'CASHBON_RECEIVABLE','d'=>0,'c'=>$v['cashbon']],
                ['role'=>'OTHER_DEDUCTION_CLEARING','d'=>0,'c'=>$v['other_deductions']]];
        $lines=[];
        foreach($items as $x){if(!$x['d']&&!$x['c'])continue;
            $lines[]=['v11_coa_id'=>$this->coa($company,$outlet,$x['role']),'debit'=>self::money($x['d']),'credit'=>self::money($x['c']),'description'=>$x['role'].' / '.$p->payroll_batch_id];
        }
        if($legacyBridge)$this->bridge->prepare($company,$outlet,$lines);
        return $lines;
    }

    public function preview(string $id):array
    {
        $this->assertReady();$p=$this->payroll($id);
        $v=$this->components($p);$lines=$this->accrualLines($p,$v);
        $current=DB::table(self::ACC)->where('payroll_posting_id',$id)->first();
        return ['payroll_posting_id'=>$id,'company_code'=>$p->company_code,'outlet_id'=>$p->outlet_id,
            'business_date'=>$p->business_date,'batch'=>$p->payroll_batch_id,'request_type'=>$p->request_type,
            'amounts'=>array_map(fn($x)=>self::money($x),array_intersect_key($v,array_flip(['gross','deductions','net','pph21','bpjs_employee','cashbon','other_deductions']))),
            'recipient_count'=>$v['recipient_count'],'source_fingerprint'=>$v['fingerprint'],'lines'=>$lines,
            'existing_status'=>$current?->status,'general_posting_id'=>$current?->general_posting_id];
    }

    public function stageAccrual(string $id,?string $actor):array
    {
        $this->assertReady();
        if(app(\App\Services\Finance\FinanceF15ALocalGpWriterService::class)->isActive()&&!$this->hf03Enabled())
            throw new InvalidArgumentException('F15-A lokal aktif: draft Payroll I10 diblokir. Aktifkan HF03 setelah backup dan review, atau tunggu sertifikasi.');
        return DB::transaction(function()use($id,$actor):array{
            $p=$this->payroll($id,true);$v=$this->components($p);
            if($p->accrual_journal_id||DB::table('finance_payroll_payments')->where('payroll_posting_id',$id)->exists())
                throw new InvalidArgumentException('Sumber sudah mempunyai jurnal/payment legacy. Adopsi/reversal legacy diperlukan sebelum V11.');
            $old=DB::table(self::ACC)->where('payroll_posting_id',$id)->lockForUpdate()->first();
            if($old&&$old->status!=='CANCELLED'){
                if($old->source_fingerprint!==$v['fingerprint'])throw new InvalidArgumentException('Snapshot HR berubah sejak draft dibuat; audit dan koreksi source terlebih dahulu.');
                // ERP-FZ11:ACCRUAL-INTEGRITY — never acknowledge an orphaned/changed GP as idempotent.
                $linked=DB::table('finance_general_postings')->where('id',$old->general_posting_id)->first(['status']);
                if(!$linked||$linked->status!==$old->status)
                    throw new InvalidArgumentException('GP accrual tidak sinkron dengan sumber payroll; audit draft terlebih dahulu.');
                return ['id'=>(string)$old->id,'general_posting_id'=>$old->general_posting_id,'status'=>$old->status,'idempotent'=>true];
            }
            $native=$this->hf03Enabled();
            $lines=$this->accrualLines($p,$v,!$native);
            $data=['company_code'=>(string)$p->company_code,'outlet_id'=>$p->outlet_id?:null,'source_module'=>'PAYROLL',
                'source_identity'=>'HR-ACC:'.$id,'business_date'=>(string)$p->business_date,
                'marking'=>(string)$p->marking,'reference_no'=>$p->reference_no?:$p->payroll_batch_id,
                'description'=>'Accrual '.$p->request_type.' HR '.$p->payroll_batch_id,'lines'=>$lines];
            // Re-stage after deleted DRAFT requires a unique economic source key; historical rows remain archived.
            if($old)$data['source_identity']='HR-ACC:'.$id.':'.strtoupper(substr((string)Str::ulid(),-8));
            $eventId=(string)($old?->id??Str::ulid());
            if($native){
                $identity='ERP_F15A_HF03_I13:ACCRUAL:'.strtoupper($eventId);
                $gp=$this->general->stageNativeV11System([
                    'company_code'=>$data['company_code'],'outlet_id'=>$data['outlet_id'],
                    'source_code'=>'ERP11_PAYROLL','source_module'=>'PAYROLL',
                    'source_identity'=>$identity,
                    'source_key'=>'ERP11:'.$data['company_code'].':'.($data['outlet_id']?:'PT').':PAYROLL:'.hash('sha256',$identity),
                    'business_date'=>$data['business_date'],'journal_date'=>$data['business_date'],
                    'marking'=>$data['marking'],'reference_no'=>$data['reference_no'],'description'=>$data['description'],
                    'metadata'=>['f15a_hf03'=>['source_identity'=>$identity,'module'=>'I13','kind'=>'ACCRUAL','source_row_id'=>$eventId,'source_fingerprint'=>$v['fingerprint']]],
                ],$lines,$actor);
            }else $gp=$this->bridge->stage($data,$actor);
            $gpId=(string)($gp['general_posting_id']??'');
            if($gpId==='')throw new InvalidArgumentException('General Posting I10 tidak mengembalikan draft ID.');
            $row=['payroll_posting_id'=>$id,'general_posting_id'=>$gpId,'company_code'=>$p->company_code,'outlet_id'=>$p->outlet_id,
                'status'=>'DRAFT','source_fingerprint'=>$v['fingerprint'],'gross'=>self::money($v['gross']),
                'deductions'=>self::money($v['deductions']),'net'=>self::money($v['net']),
                'pph21'=>self::money($v['pph21']),'bpjs_employee'=>self::money($v['bpjs_employee']),
                'cashbon'=>self::money($v['cashbon']),'other_deductions'=>self::money($v['other_deductions']),
                'recipient_count'=>$v['recipient_count'],'posted_journal_id'=>null,'reversal_journal_id'=>null,
                'created_by_user_id'=>$actor,'updated_at'=>now()];
            if($old){DB::table(self::ACC)->where('id',$old->id)->update($row);$key=$old->id;}
            else {$key=$eventId;DB::table(self::ACC)->insert(['id'=>$key,'created_at'=>now()]+$row);}
            return ['id'=>$key,'general_posting_id'=>$gpId,'status'=>'DRAFT','idempotent'=>false];
        },3);
    }

    private function activeAccrual(string $id,bool $lock=false):object
    {
        $q=DB::table(self::ACC.' as a')->join('finance_general_postings as g','g.id','=','a.general_posting_id')
            ->where('a.payroll_posting_id',$id)->where('a.status','POSTED')->where('g.status','POSTED');
        if($lock)$q->lockForUpdate();
        $a=$q->select('a.*')->first();
        if(!$a)throw new InvalidArgumentException('Accrual General Posting V11 belum POSTED atau sudah direversal.');
        return $a;
    }

    private function reserved(string $id):int
    {
        $items=DB::table(self::PAY)->where('payroll_posting_id',$id)->whereIn('status',['DRAFT','POSTED'])->pluck('amount');
        return $items->reduce(fn($sum,$v)=>$sum+self::cents((string)$v),0);
    }

    public function payments(string $id):array
    {
        $this->assertReady();$this->payroll($id);
        $ac=DB::table(self::ACC)->where('payroll_posting_id',$id)->first();
        return ['accrual'=>$ac?(array)$ac:null,'items'=>DB::table(self::PAY)->where('payroll_posting_id',$id)->orderByDesc('created_at')->limit(100)->get()->map(fn($r)=>(array)$r)->all(),
            'reserved_amount'=>self::money($this->reserved($id))];
    }

    public function stagePayment(string $id,array $data,?string $actor):array
    {
        $this->assertReady();
        if(app(\App\Services\Finance\FinanceF15ALocalGpWriterService::class)->isActive()&&!$this->hf03Enabled())
            throw new InvalidArgumentException('F15-A lokal aktif: draft pembayaran HR I10 diblokir. Aktifkan HF03 setelah review.');
        return DB::transaction(function()use($id,$data,$actor):array{
            $p=$this->payroll($id,true);$acc=$this->activeAccrual($id,true);
            $key=trim((string)$data['idempotency_key']);$old=DB::table(self::PAY)->where('idempotency_key',$key)->first();
            // ERP-FZ11:PAYMENT-IDENTITY — a retry may never change amount/date/bank reference or reuse a stale GP.
            if($old){
                $linked=DB::table('finance_general_postings')->where('id',$old->general_posting_id)->first(['status']);
                if($old->payroll_posting_id!==$id
                    || self::cents((string)$old->amount)!==self::cents($data['amount'],false)
                    || (string)$old->payment_date!==(string)$data['payment_date']
                    || (string)$old->bank_reference!==trim((string)$data['bank_reference'])
                    || !$linked || $linked->status!==$old->status)
                    throw new InvalidArgumentException('Kunci pembayaran pernah dipakai dengan isi berbeda atau GP tidak sinkron. Audit dahulu.');
                return ['id'=>$old->id,'general_posting_id'=>$old->general_posting_id,'status'=>$old->status,'idempotent'=>true];
            }
            if(empty($data['transfer_confirmed']))throw new InvalidArgumentException('Pembayaran hanya dapat dicatat setelah transfer bank benar-benar terkonfirmasi.');
            $amount=self::cents($data['amount'],false);
            $net=self::cents((string)$p->net_pay);
            if($amount>$net-$this->reserved($id))throw new InvalidArgumentException('Jumlah pembayaran melebihi outstanding setelah memperhitungkan draft lain.');
            if(DB::table('finance_payroll_payments')->where('payroll_posting_id',$id)->where('status','POSTED')->exists())
                throw new InvalidArgumentException('Sumber memiliki payment legacy. Tidak boleh mencampur pembayaran legacy dan V11.');
            $bankRef=trim((string)$data['bank_reference']);
            if(mb_strlen($bankRef)<5)throw new InvalidArgumentException('Referensi mutasi bank wajib diisi minimal lima karakter.');
            if(DB::table(self::PAY)->where('company_code',$p->company_code)->where('bank_reference',$bankRef)->whereIn('status',['DRAFT','POSTED'])->exists())
                throw new InvalidArgumentException('Referensi transfer bank sudah digunakan oleh pembayaran lain dalam PT ini.');
            $paymentId=(string)Str::ulid();$bank=$this->coa((string)$p->company_code,$p->outlet_id?:null,'BANK_PAYMENT');
            $liability=$this->coa((string)$p->company_code,$p->outlet_id?:null,'SALARY_PAYABLE');
            if($liability===$bank)throw new InvalidArgumentException('CoA bank tidak boleh sama dengan hutang gaji.');
            $lines=[['v11_coa_id'=>$liability,'debit'=>self::money($amount),'credit'=>'0.00','description'=>'Pelunasan hutang gaji/bonus '.$p->payroll_batch_id],
                ['v11_coa_id'=>$bank,'debit'=>'0.00','credit'=>self::money($amount),'description'=>'Transfer bank '.$bankRef]];
            $native=$this->hf03Enabled();
            if(!$native)$this->bridge->prepare((string)$p->company_code,$p->outlet_id?:null,$lines);
            $gpData=['company_code'=>$p->company_code,'outlet_id'=>$p->outlet_id?:null,
                'source_module'=>'PAYROLL','source_identity'=>'HR-PAY:'.$paymentId,'business_date'=>$data['payment_date'],
                'marking'=>$p->marking,'reference_no'=>$bankRef,'description'=>'Pembayaran '.$p->request_type.' HR '.$p->payroll_batch_id,
                'lines'=>$lines];
            if($native){
                $identity='ERP_F15A_HF03_I13:PAYMENT:'.strtoupper($paymentId);
                $gp=$this->general->stageNativeV11System(array_replace($gpData,[
                    'source_code'=>'ERP11_PAYROLL','source_identity'=>$identity,
                    'source_key'=>'ERP11:'.$p->company_code.':'.($p->outlet_id?:'PT').':PAYROLL:'.hash('sha256',$identity),
                    'journal_date'=>$data['payment_date'],
                    'metadata'=>['f15a_hf03'=>['source_identity'=>$identity,'module'=>'I13','kind'=>'PAYMENT','source_row_id'=>$paymentId,
                        'source_fingerprint'=>hash('sha256',json_encode([$id,$bankRef,$data['payment_date'],self::money($amount),$bank,$liability],JSON_THROW_ON_ERROR))]],
                ]),$lines,$actor);
            }else $gp=$this->bridge->stage($gpData,$actor);
            $gpId=(string)($gp['general_posting_id']??'');if(!$gpId)throw new InvalidArgumentException('Draft General Posting payment tidak terbentuk.');
            DB::table(self::PAY)->insert(['id'=>$paymentId,'payroll_posting_id'=>$id,'general_posting_id'=>$gpId,'idempotency_key'=>$key,
                'company_code'=>$p->company_code,'status'=>'DRAFT','amount'=>self::money($amount),
                'payment_date'=>$data['payment_date'],'bank_v11_coa_id'=>$bank,'bank_reference'=>$bankRef,
                'transfer_confirmed_at'=>now(),'created_by_user_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            return ['id'=>$paymentId,'general_posting_id'=>$gpId,'status'=>'DRAFT','idempotent'=>false,
                'outstanding_after_reservation'=>self::money($net-$this->reserved($id))];
        },3);
    }

    /** General Posting hooks. All callbacks run within the existing GL database transaction. */
    private function forGeneral(object $g,bool $lock=false):array
    {
        if(!Schema::hasTable(self::ACC))return [null,null];
        $a=DB::table(self::ACC)->where('general_posting_id',$g->id);if($lock)$a->lockForUpdate();
        $acc=$a->first();if($acc)return ['accrual',$acc];
        $p=DB::table(self::PAY)->where('general_posting_id',$g->id);if($lock)$p->lockForUpdate();
        $pay=$p->first();return $pay?['payment',$pay]:[null,null];
    }

    public function beforeGeneralPost(object $g):void
    {
        [$type,$record]=$this->forGeneral($g,true);if(!$record)return;
        if($record->status!=='DRAFT')throw new InvalidArgumentException('I13 source belum berada pada DRAFT.');
        if($type==='accrual'){
            $p=$this->payroll((string)$record->payroll_posting_id,true);$v=$this->components($p);
            if($v['fingerprint']!==$record->source_fingerprint)throw new InvalidArgumentException('HR/PPh21 snapshot berubah sejak draft; tidak boleh POST.');
            $expected=$this->accrualLines($p,$v);
        }else{
            $this->activeAccrual((string)$record->payroll_posting_id,true);
            $p=$this->payroll((string)$record->payroll_posting_id,true);
            $amount=self::cents((string)$record->amount);
            $expected=[['v11_coa_id'=>$this->coa((string)$p->company_code,$p->outlet_id?:null,'SALARY_PAYABLE'),'debit'=>self::money($amount),'credit'=>'0.00'],
                ['v11_coa_id'=>(string)$record->bank_v11_coa_id,'debit'=>'0.00','credit'=>self::money($amount)]];
            if($amount>self::cents((string)$p->net_pay))throw new InvalidArgumentException('Payment melebihi hutang gaji.');
        }
        // Liability and bank settlement totals are immutable despite editable draft expense allocation.
        $preview=$this->general->previewOne((string)$g->id);
        $reference=$this->bridge->prepare((string)$g->company_code,$g->outlet_id?:null,$expected);
        $expectedTotals=[];
        foreach($reference['lines'] as $line){$id=(string)$line['account_id'];$expectedTotals[$id][0]=($expectedTotals[$id][0]??0)+self::cents((string)$line['debit']);$expectedTotals[$id][1]=($expectedTotals[$id][1]??0)+self::cents((string)$line['credit']);}
        $actual=[];
        foreach($preview['lines'] as $line){$account=(string)$line['account_id'];$actual[$account][0]=($actual[$account][0]??0)+self::cents((string)$line['debit']);$actual[$account][1]=($actual[$account][1]??0)+self::cents((string)$line['credit']);}
        ksort($actual);ksort($expectedTotals);
        if($actual!==$expectedTotals){
            // Drafts are editable, but source-backed recognition cannot silently alter obligations.
            throw new InvalidArgumentException('Baris accrual/payment Payroll berbeda dari snapshot HR dan mapping yang dikunci. Koreksi sumber/mapping sebelum POST.');
        }
    }

    public function afterGeneralPost(object $g,string $journalId,?string $actor):void
    {
        [$type,$r]=$this->forGeneral($g,true);if(!$r)return;
        if($type==='accrual'){
            DB::table(self::ACC)->where('id',$r->id)->update(['status'=>'POSTED','posted_journal_id'=>$journalId,'reversal_journal_id'=>null,'updated_at'=>now()]);
            DB::table('finance_payroll_posting_inbox')->where('id',$r->payroll_posting_id)->update([
                'status'=>'ACCRUED','accrual_journal_id'=>$journalId,'accrued_at'=>now(),'accrued_by_user_id'=>$actor,'balance_due'=>$r->net,'updated_at'=>now()]);
        }else{
            DB::table(self::PAY)->where('id',$r->id)->update(['status'=>'POSTED','posted_journal_id'=>$journalId,'reversal_journal_id'=>null,'updated_at'=>now()]);
            $this->syncPaid((string)$r->payroll_posting_id);
        }
    }

    private function syncPaid(string $id):void
    {
        $p=$this->payroll($id,true);$acc=DB::table(self::ACC)->where('payroll_posting_id',$id)->first();
        $paid=$this->reservedPosted($id);$net=self::cents((string)$p->net_pay);
        if($paid>$net)throw new InvalidArgumentException('Pembayaran melebihi nilai net HR.');
        $status=$acc&&$acc->status==='POSTED'?($paid===$net?'PAID':($paid>0?'PARTIALLY_PAID':'ACCRUED')):'APPROVED';
        DB::table('finance_payroll_posting_inbox')->where('id',$id)->update(['paid_total'=>self::money($paid),'balance_due'=>self::money($net-$paid),'status'=>$status,'updated_at'=>now()]);
    }

    public function hf03Enabled():bool
    {
        return app(\App\Services\Finance\FinanceF15ALocalGpWriterService::class)
            ->laneStatus()['payroll_purchasing_domain_enabled'];
    }

    /** Recompute protected HR/PPh21 and payment lines without using legacy CoA. */
    public function hf03Evidence(object $gp,object $event,string $type):array
    {
        $p=$this->payroll((string)$event->payroll_posting_id,true);
        if($gp->status==='POSTED')$this->beforeGeneralReopen($gp);
        if((string)$p->company_code!==(string)$gp->company_code
            ||(string)($p->outlet_id??'')!==(string)($gp->outlet_id??''))
            throw new InvalidArgumentException('PT/outlet sumber Payroll berubah.');
        if($type==='ACCRUAL'){
            $v=$this->components($p);
            if(!hash_equals((string)$event->source_fingerprint,$v['fingerprint']))
                throw new InvalidArgumentException('Fingerprint HR/PPh21 berubah sejak GP DRAFT.');
            return ['lines'=>$this->accrualLines($p,$v,false),'fingerprint'=>$v['fingerprint']];
        }
        if($type!=='PAYMENT')throw new InvalidArgumentException('Jenis payroll HF03 tidak dikenal.');
        $this->activeAccrual((string)$p->id,true);
        if(!$event->transfer_confirmed_at||mb_strlen(trim((string)$event->bank_reference))<5)
            throw new InvalidArgumentException('Pembayaran HR harus memiliki referensi dan konfirmasi bank.');
        $amount=self::cents((string)$event->amount,false);
        if($amount>self::cents((string)$p->net_pay))throw new InvalidArgumentException('Payment melebihi net HR.');
        $liability=$this->coa((string)$p->company_code,$p->outlet_id?:null,'SALARY_PAYABLE');
        $bank=$this->coa((string)$p->company_code,$p->outlet_id?:null,'BANK_PAYMENT');
        if($bank===$liability||(string)$event->bank_v11_coa_id!==$bank)
            throw new InvalidArgumentException('Bank/liability mapping HR berubah.');
        return ['lines'=>[
            ['v11_coa_id'=>$liability,'debit'=>self::money($amount),'credit'=>'0.00'],
            ['v11_coa_id'=>$bank,'debit'=>'0.00','credit'=>self::money($amount)],
        ],'fingerprint'=>hash('sha256',json_encode([$p->id,$event->bank_reference,$event->payment_date,
            self::money($amount),$bank,$liability],JSON_THROW_ON_ERROR))];
    }

    public function hf03RefreshPaid(string $payrollPostingId):void { $this->syncPaid($payrollPostingId); }
    private function reservedPosted(string $id):int
    {
        return DB::table(self::PAY)->where('payroll_posting_id',$id)->where('status','POSTED')->pluck('amount')
            ->reduce(fn($v,$a)=>$v+self::cents((string)$a),0);
    }

    public function beforeGeneralReopen(object $g):void
    {
        [$type,$r]=$this->forGeneral($g,true);if(!$r)return;
        if($type==='accrual'&&DB::table(self::PAY)->where('payroll_posting_id',$r->payroll_posting_id)
            ->whereIn('status',['DRAFT','POSTED'])->exists())
            throw new InvalidArgumentException('Accrual Payroll memiliki pembayaran draft/posted. Batalkan atau reversal pembayaran lebih dahulu.');
    }
    public function afterGeneralReopen(object $g,string $reversalId,?string $actor):void
    {
        [$type,$r]=$this->forGeneral($g,true);if(!$r)return;
        if($type==='accrual'){
            DB::table(self::ACC)->where('id',$r->id)->update(['status'=>'DRAFT','reversal_journal_id'=>$reversalId,'updated_at'=>now()]);
            $this->syncPaid((string)$r->payroll_posting_id);
        }else{
            DB::table(self::PAY)->where('id',$r->id)->update(['status'=>'REVERSED','reversal_journal_id'=>$reversalId,'updated_at'=>now()]);
            $this->syncPaid((string)$r->payroll_posting_id);
        }
    }
    public function beforeGeneralDelete(object $g):void
    {
        [$type,$r]=$this->forGeneral($g,true);if(!$r)return;
        if($type==='accrual'){
            if(DB::table(self::PAY)->where('payroll_posting_id',$r->payroll_posting_id)->whereIn('status',['DRAFT','POSTED'])->exists())
                throw new InvalidArgumentException('Batalkan draft payment terlebih dahulu.');
            DB::table(self::ACC)->where('id',$r->id)->update(['status'=>'CANCELLED','general_posting_id'=>null,'updated_at'=>now()]);
        }else DB::table(self::PAY)->where('id',$r->id)->update(['status'=>'CANCELLED','general_posting_id'=>null,'updated_at'=>now()]);
    }
}
