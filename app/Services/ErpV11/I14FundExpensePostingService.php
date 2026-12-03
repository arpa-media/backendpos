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
 * I14: PRv2 and reimbursement evidence -> ONE General Posting I10 registry.
 * PO is an off-ledger commitment. All economic stages are DRAFT first.
 * No bank transfers, no general-ledger inserts, no changes to PRv2 approval state.
 */
final class I14FundExpensePostingService
{
    private const MAP='finance_v11_i14_account_maps';
    private const EVENTS='finance_v11_i14_events';
    public const STAGES=['PO_COMMITMENT','ADVANCE','SHORTFALL_ADVANCE','SURPLUS_REFUND','REALIZATION','REIMBURSE_AP','REIMBURSE_PAY'];
    public const ROLES=['ADVANCE_ASSET','BANK_CASH','REALIZED_EXPENSE','REALIZED_ASSET','VAT_INPUT','REIMBURSE_PAYABLE'];

    public function __construct(
        private readonly I10GeneralPostingBridgeService $bridge,
        private readonly FinanceGeneralPostingService $general,
        private readonly FinanceScopeResolver $scope,
    ) {}

    public static function cents(mixed $value,bool $allowZero=true):int
    {
        $s=trim((string)$value);
        if(!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$s)) throw new InvalidArgumentException('Nominal wajib desimal nonnegatif dengan maksimal dua angka pecahan.');
        [$units,$fractions]=array_pad(explode('.',$s,2),2,'');
        $c=(int)$units*100+(int)str_pad($fractions,2,'0');
        if(!$allowZero&&$c===0)throw new InvalidArgumentException('Nominal harus lebih dari nol.');
        return $c;
    }
    public static function money(int $c):string {return number_format($c/100,2,'.','');}

    public function assertReady():void
    {
        $this->bridge->assertReady();
        foreach ([self::MAP,self::EVENTS,'pur_v2_requests','pur_v2_purchase_orders','pur_v2_ap_liabilities',
            'pur_v2_disbursements','pur_v2_realizations','pur_v2_realization_documents','pur_v2_final_reviews',
            'pur_v2_goods_receipts','pur_v2_finance_settlements','pur_v2_settlement_legs',
            'pur_v2_tax_reviews','finance_treasury_accounts','pur_v2_reimbursements','pur_v2_reimbursement_lines',
            'pur_v2_reimbursement_documents','pur_v2_reimbursement_payouts'] as $table) {
            if(!Schema::hasTable($table))throw new InvalidArgumentException("I14 requires {$table}; run PRv2 and ERP V11 migrations.");
        }
        if(config('purchasing_v2_i14.posting_enabled',false)===true)
            throw new InvalidArgumentException('PRv2 legacy auto-post sedang aktif. Nonaktifkan posting_enabled dan audit jurnal legacy sebelum I14 V11.');
    }

    private function request(string $id,bool $lock=false):object
    {
        $q=DB::table('pur_v2_requests')->where('id',$id);
        if($lock)$q->lockForUpdate();
        $r=$q->first();
        if(!$r||!in_array((string)$r->mode,['PENGAJUAN','REIMBURSE'],true))
            throw new InvalidArgumentException('Dokumen PRv2/Reimburse tidak ditemukan.');
        $company=strtoupper((string)$r->company_code);
        if(!in_array($company,['BKJB','MDMF','APB'],true))throw new InvalidArgumentException('PT sumber tidak dikenal.');
        $this->scope->resolve($company,$r->outlet_id?:null);
        if((string)$r->currency!=='IDR')throw new InvalidArgumentException('I14 hanya menerima transaksi IDR.');
        return $r;
    }

    private function existingLegacy(string $id):void
    {
        if(DB::table('pur_v2_settlement_legs as l')->join('pur_v2_finance_settlements as s','s.id','=','l.settlement_id')
            ->where('s.request_id',$id)->exists())
            throw new InvalidArgumentException('Dokumen sudah memiliki jurnal settlement PRv2 legacy. Lakukan audit/reversal dahulu.');
        if(DB::table('pur_v2_ap_liabilities')->where('request_id',$id)
            ->whereNotIn('gl_posting_status',['NOT_POSTED','NO_AP_GL'])->exists())
            throw new InvalidArgumentException('Dokumen sudah memiliki AP/GL legacy. Tidak boleh diposting dua kali.');
        if(DB::table('pur_v2_reimbursement_payouts')->where('request_id',$id)
            ->whereNotIn('gl_status',['NOT_POSTED'])->exists())
            throw new InvalidArgumentException('Reimburse memiliki posting GL legacy. Reconcile terlebih dahulu.');
        // Legacy PRv2 I14 source keys are distinct from I10 V11's ERP11 keys.
        if(DB::table('finance_general_postings')->where('source_key','like','PURV2:I14:'.$id.':%')
            ->whereIn('status',['DRAFT','POSTED'])->exists())
            throw new InvalidArgumentException('Sudah ada General Posting settlement PRv2 legacy untuk dokumen ini.');
    }

    private function source(string $id,string $stage,bool $lock=false):array
    {
        if(!in_array($stage,self::STAGES,true))throw new InvalidArgumentException('Tahap posting I14 tidak valid.');
        $r=$this->request($id,$lock);$this->existingLegacy($id);
        $company=(string)$r->company_code;$outlet=$r->outlet_id?:null;
        $base=['request_id'=>$id,'request_number'=>(string)$r->request_number,'mode'=>(string)$r->mode,
            'company_code'=>$company,'outlet_id'=>$outlet,'chamber'=>(string)$r->source_chamber,
            'category_code'=>(string)$r->category_code,'stage'=>$stage];
        $po=DB::table('pur_v2_purchase_orders')->where('request_id',$id)->first();
        if(in_array($stage,['PO_COMMITMENT','ADVANCE','SHORTFALL_ADVANCE','SURPLUS_REFUND','REALIZATION'],true)) {
            // I26: I09 changes PO status ISSUED -> RELEASED after a valid transfer.
            // A ledger ADVANCE/REALIZATION must never be staged against an untransferred PO.
            $requiredPoStatus=$stage==='PO_COMMITMENT'?'ISSUED':'RELEASED';
            if($r->mode!=='PENGAJUAN'||!$po||$po->company_code!==$company||$po->status!==$requiredPoStatus)
                throw new InvalidArgumentException("Status PO belum {$requiredPoStatus} untuk tahap {$stage} pada PT ini.");
        }
        if($stage==='PO_COMMITMENT') {
            $ap=DB::table('pur_v2_ap_liabilities')->where('request_id',$id)->first();
            if(!$ap||(string)$ap->purchase_order_id!==(string)$po->id)
                throw new InvalidArgumentException('Provisional AP PO tidak ditemukan.');
            return $base+['amount'=>self::money(self::cents((string)$po->estimated_total,false)),
                'business_date'=>substr((string)$po->issued_at,0,10),'source_id'=>(string)$po->id,
                'approval_task_id'=>(string)$po->approval_task_id,'approval_event_id'=>(string)$po->issue_event_id,
                'non_ledger'=>true];
        }
        if($stage==='ADVANCE') {
            $d=DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
            if(!$d||(string)$d->purchase_order_id!==(string)$po->id||(string)$d->company_code!==$company||(string)$d->status!=='RELEASED'
                ||!$d->release_event_id||!$d->proof_sha256||!$d->proof_storage_path||!$d->bank_transfer_reference)
                throw new InvalidArgumentException('Release PO belum terkonfirmasi dengan bukti bank lengkap.');
            // Validation applies during PREVIEW, STAGE and the final GP POST guard.
            // The original bank proof must still exist and match its signed hash;
            // another Treasury Bank Out with the same reference blocks duplicate GL.
            app(\App\Services\ErpPdFixV1\I26AdvanceHandoffService::class)->assertProofIntegrity($d,$id);
            app(\App\Services\ErpPdFixV1\I26AdvanceHandoffService::class)->assertNoTreasuryDuplicate($d);
            return $base+['amount'=>self::money(self::cents((string)$d->amount,false)),
                'business_date'=>(string)$d->transferred_on,'source_id'=>(string)$d->id,
                'treasury_account_id'=>(string)$d->funding_treasury_account_id,
                'bank_reference'=>(string)$d->bank_transfer_reference,
                'proof_sha256'=>(string)$d->proof_sha256,'release_event_id'=>(string)$d->release_event_id];
        }
        if(in_array($stage,\App\Services\ErpPdFixV1\I27VarianceEvidenceService::STAGES,true)) {
            return app(\App\Services\ErpPdFixV1\I27VarianceEvidenceService::class)->snapshot($id,$stage,$r,$base);
        }
        if($stage==='REALIZATION') {
            if(!in_array((string)$r->status,['GR_COMPLETED'],true))
                throw new InvalidArgumentException('Realisasi belum final atau sudah masuk settlement legacy.');
            $gr=DB::table('pur_v2_goods_receipts')->where('request_id',$id)->first();
            $real=DB::table('pur_v2_realizations')->where('request_id',$id)->first();
            $final=DB::table('pur_v2_final_reviews')->where('request_id',$id)->first();
            $st=DB::table('pur_v2_finance_settlements')->where('request_id',$id)->first();
            $d=DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
            $tax=DB::table('pur_v2_tax_reviews')->where('request_id',$id)->first();
            if(!$gr||!$real||!$final||!$st||!$d||!$tax||(string)$gr->status!=='COMPLETED'
                ||(string)$final->status!=='APPROVED'||(string)$tax->status!=='APPROVED'
                ||(string)$st->status!=='PENDING_POSTING'||(string)$gr->company_code!==$company
                ||(string)$real->company_code!==$company||(string)$st->company_code!==$company
                ||(string)$st->goods_receipt_id!==(string)$gr->id||(string)$gr->realization_id!==(string)$real->id
                ||(string)$final->realization_id!==(string)$real->id)
                throw new InvalidArgumentException('Final approval, GR, tax, dan settlement belum konsisten.');
            $classification=(string)$real->classification;
            if(!in_array($classification,['SESUAI','KURANG','LEBIH'],true))
                throw new InvalidArgumentException('Klasifikasi realisasi tidak dikenal.');
            $varianceStage=null;$variance=null;
            if($classification!=='SESUAI') {
                $varianceStage=$classification==='KURANG'?'SHORTFALL_ADVANCE':'SURPLUS_REFUND';
                // Evidence is immutable and PT-checked again before GP POST.
                $variance=app(\App\Services\ErpPdFixV1\I27VarianceEvidenceService::class)
                    ->snapshot($id,$varianceStage,$r,$base);
                $released=self::cents((string)$d->amount,false);
                $actual=self::cents((string)$real->actual_total,false);
                if(abs($actual-$released)!==self::cents((string)$variance['amount'],false))
                    throw new InvalidArgumentException('Selisih realisasi tidak cocok dengan bukti bank tambahan/pengembalian.');
            }
            $amount=self::cents((string)$real->actual_total,false);
            if($amount!==self::cents((string)$gr->actual_total)
                ||$amount!==self::cents((string)$st->actual_amount)
                ||($classification==='SESUAI'&&$amount!==self::cents((string)$d->amount))
                ||!hash_equals((string)$gr->snapshot_sha256,(string)$final->snapshot_sha256))
                throw new InvalidArgumentException('Nilai atau snapshot realisasi berubah sejak Final Approval.');
            $docs=DB::table('pur_v2_realization_documents')->where('realization_id',$real->id)->get(['document_type','sha256']);
            foreach(['INVOICE','SUPPORT'] as $kind)if(!$docs->contains('document_type',$kind))
                throw new InvalidArgumentException('Bukti invoice dan pendukung realisasi wajib lengkap.');
            $pph=self::cents((string)$tax->pph_amount);
            if($pph!==0)throw new InvalidArgumentException('PPH withholding memerlukan pengakuan hutang pajak terpisah; belum aman di I14.');
            $vat=self::cents((string)$tax->ppn_amount);
            if($vat>$amount)throw new InvalidArgumentException('Nilai PPN melebihi total realisasi.');
            return $base+['amount'=>self::money($amount),'business_date'=>CarbonImmutable::parse((string)$gr->completed_at)->timezone('Asia/Makassar')->toDateString(),
                'source_id'=>(string)$gr->id,'final_review_id'=>(string)$final->id,
                'snapshot_sha256'=>(string)$gr->snapshot_sha256,'tax_review_id'=>(string)$tax->id,
                'classification'=>$classification,'variance_stage'=>$varianceStage,
                'variance_id'=>$variance['source_id']??null,'variance_proof_sha256'=>$variance['proof_sha256']??null,
                'variance_event_id'=>$variance['proof_event_id']??null,
                'vat'=>self::money($vat),'net_expense'=>self::money($amount-$vat),'proof_sha256'=>hash('sha256',$docs->sortBy('document_type')->pluck('sha256')->implode('|'))];
        }
        if($r->mode!=='REIMBURSE')throw new InvalidArgumentException('Tahap ini hanya untuk Reimburse PRv2.');
        $claim=DB::table('pur_v2_reimbursements')->where('request_id',$id)->first();
        if(!$claim||!$claim->approved_at||!$claim->finance_reviewer_user_id||!$claim->finance_approver_user_id
            ||(string)$claim->finance_reviewer_user_id===(string)$claim->finance_approver_user_id)
            throw new InvalidArgumentException('Reimburse belum mempunyai approval Finance Reviewer dan Approver yang berbeda.');
        $amount=self::cents((string)$claim->total_paid,false);
        $lines=DB::table('pur_v2_reimbursement_lines')->where('request_id',$id)->pluck('paid_total');
        $sum=$lines->reduce(fn($n,$v)=>$n+self::cents((string)$v),0);
        if(!$lines->count()||$sum!==$amount)throw new InvalidArgumentException('Nominal rincian Reimburse tidak cocok dengan total klaim.');
        $documents=DB::table('pur_v2_reimbursement_documents')->where('request_id',$id)
            ->where('claim_revision',$claim->claim_revision)->get(['kind','sha256']);
        foreach(['INVOICE','PERSONAL_PAYMENT'] as $kind)if(!$documents->contains('kind',$kind))
            throw new InvalidArgumentException('Reimburse harus memiliki bukti invoice dan pembayaran pribadi yang masih berlaku.');
        if($stage==='REIMBURSE_AP') {
            if(!in_array((string)$r->status,['APPROVED_FOR_PAYMENT','PAID','SETTLED'],true))
                throw new InvalidArgumentException('Reimburse belum disetujui Finance.');
            return $base+['amount'=>self::money($amount),'business_date'=>CarbonImmutable::parse((string)$claim->approved_at)->timezone('Asia/Makassar')->toDateString(),
                'source_id'=>$id,'claim_revision'=>(int)$claim->claim_revision,
                'reviewer_id'=>(string)$claim->finance_reviewer_user_id,'approver_id'=>(string)$claim->finance_approver_user_id,
                'approval_at'=>(string)$claim->approved_at,'proof_sha256'=>hash('sha256',$documents->sortBy('kind')->pluck('sha256')->implode('|'))];
        }
        $payment=DB::table('pur_v2_reimbursement_payouts')->where('request_id',$id)->first();
        if(!$payment||!$payment->release_event_id||!$payment->proof_sha256||!$payment->proof_path
            ||(string)$payment->company_code!==$company||$amount!==self::cents((string)$payment->amount)
            ||(string)$payment->treasury_account_id!==(string)$claim->finance_treasury_account_id)
            throw new InvalidArgumentException('Payout Reimburse belum valid/terkonfirmasi.');
        app(\App\Services\ErpPdFixV1\I27VarianceEvidenceService::class)->assertReimburseProof($payment,$id);
        return $base+['amount'=>self::money($amount),'business_date'=>(string)$payment->transferred_on,
            'source_id'=>(string)$payment->id,'treasury_account_id'=>(string)$payment->treasury_account_id,
            'bank_reference'=>(string)$payment->bank_reference,'proof_sha256'=>(string)$payment->proof_sha256,
            'release_event_id'=>(string)$payment->release_event_id];
    }

    private function fingerprint(array $snapshot):string
    {
        ksort($snapshot);
        return hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    }

    private function mapping(string $company,?string $outlet,string $role,string $treasury=''):string
    {
        $q=DB::table(self::MAP)->where('company_code',$company)->where('role',$role)
            ->where('treasury_account_id',$treasury)->where('is_active',true);
        $q->where(fn($q)=>$q->whereNull('outlet_id')->when($outlet,fn($q)=>$q->orWhere('outlet_id',$outlet)))
            ->orderByRaw('CASE WHEN outlet_id IS NULL THEN 1 ELSE 0 END');
        if($role==='BANK_CASH'&&$treasury==='')throw new InvalidArgumentException('Bank harus memiliki mapping treasury ID yang spesifik.');
        $v=$q->first();
        if(!$v)throw new InvalidArgumentException("Mapping I14 {$role} belum tersedia untuk {$company} / ".($outlet?:'PT'));
        return (string)$v->v11_coa_id;
    }

    public function mapOptions(string $company,?string $outlet):array
    {
        $this->assertReady();$this->scope->resolve($company,$outlet);
        return ['roles'=>self::ROLES,'accounts'=>$this->bridge->options($company)['accounts'],
            'treasury_accounts'=>DB::table('finance_treasury_accounts')->where('company_code',$company)
                ->where('account_type','BANK')->where('is_active',true)->orderBy('code')
                ->get(['id','code','name'])->map(fn($r)=>(array)$r)->all(),
            'mapping'=>DB::table(self::MAP)->where('company_code',$company)
                ->where(fn($q)=>$q->whereNull('outlet_id')->when($outlet,fn($q)=>$q->orWhere('outlet_id',$outlet)))
                ->orderBy('role')->get()->map(fn($r)=>(array)$r)->all()];
    }

    public function saveMap(array $d,?string $actor):array
    {
        $this->assertReady();$company=strtoupper((string)$d['company_code']);$outlet=$d['outlet_id']??null;
        $this->scope->resolve($company,$outlet);
        $role=(string)$d['role'];$treasury=trim((string)($d['treasury_account_id']??''));
        if(!in_array($role,self::ROLES,true)||($role==='BANK_CASH')!==($treasury!==''))
            throw new InvalidArgumentException('Peran CoA atau nomor treasury tidak valid.');
        $id=(string)$d['v11_coa_id'];
        $coa=DB::table('finance_v11_i10_coa_gl_bridges as b')
            ->join('finance_v11_company_coas as c','c.id','=','b.v11_coa_id')
            ->join('finance_chart_of_accounts as l','l.id','=','b.legacy_coa_id')
            ->where('b.company_code',$company)->where('c.company_code',$company)
            ->where('b.v11_coa_id',$id)->where('b.is_active',true)->where('c.is_active',true)
            ->where('c.is_header',false)->where('c.is_postable',true)
            ->where('l.is_active',true)->where('l.is_postable',true)
            ->first(['c.code','l.code as legacy_code','l.id as legacy_coa_id','l.account_type']);
        if(!$coa||(string)$coa->code!==(string)$coa->legacy_code)
            throw new InvalidArgumentException('CoA tidak memiliki crosswalk GL aktif dengan kode sama di PT ini.');
        $allowed=match($role){'BANK_CASH','ADVANCE_ASSET','REALIZED_ASSET','VAT_INPUT'=>['ASSET'],
            'REIMBURSE_PAYABLE'=>['LIABILITY'],default=>['EXPENSE','OTHER_EXPENSE']};
        if(!in_array((string)$coa->account_type,$allowed,true))
            throw new InvalidArgumentException('Account type tidak cocok untuk peran I14.');
        if($role==='BANK_CASH'){
            $treasuryAccount=DB::table('finance_treasury_accounts')->where('id',$treasury)
                ->where('company_code',$company)->where('account_type','BANK')->where('is_active',true)->first(['finance_coa_id']);
            if(!$treasuryAccount || (string)$treasuryAccount->finance_coa_id!==(string)$coa->legacy_coa_id)
                throw new InvalidArgumentException('Mapping rekening treasury harus memakai CoA legacy bank yang sama dan PT yang tepat.');
        }
        $key=hash('sha256',$company.'|'.($outlet?:'PT').'|'.$role.'|'.$treasury);
        return DB::transaction(function()use($company,$outlet,$role,$treasury,$id,$key,$actor):array{
            $old=DB::table(self::MAP)->where('mapping_key',$key)->lockForUpdate()->first();
            if($old&&$old->v11_coa_id!==$id&&DB::table(self::EVENTS)->where('company_code',$company)
                ->whereIn('status',['DRAFT','POSTED'])->exists())
                throw new InvalidArgumentException('Mapping CoA tidak dapat diganti ketika ada draft/posted I14 pada PT ini.');
            $row=['company_code'=>$company,'outlet_id'=>$outlet,'role'=>$role,
                'treasury_account_id'=>$treasury,'v11_coa_id'=>$id,'is_active'=>true,
                'updated_by_user_id'=>$actor,'updated_at'=>now()];
            if($old)DB::table(self::MAP)->where('id',$old->id)->update($row);
            else DB::table(self::MAP)->insert(['id'=>(string)Str::ulid(),'mapping_key'=>$key,'created_at'=>now()]+$row);
            return ['role'=>$role,'company_code'=>$company,'outlet_id'=>$outlet,'treasury_account_id'=>$treasury,'v11_coa_id'=>$id];
        },3);
    }

    private function lines(array $s,bool $legacyBridge=true):array
    {
        $c=$s['company_code'];$o=$s['outlet_id'];$amount=self::cents($s['amount'],false);
        $line=static fn(string $id,int $d,int $k,string $note):array=>['v11_coa_id'=>$id,
            'debit'=>self::money($d),'credit'=>self::money($k),'description'=>$note];
        $bank=fn()=> $this->mapping($c,$o,'BANK_CASH',(string)$s['treasury_account_id']);
        $advance=fn()=> $this->mapping($c,$o,'ADVANCE_ASSET');
        $payable=fn()=> $this->mapping($c,$o,'REIMBURSE_PAYABLE');
        $result=match($s['stage']){
            'ADVANCE'=>[$line($advance(),$amount,0,'Uang muka dana '. $s['request_number']),
                $line($bank(),0,$amount,'Transfer terkonfirmasi '.$s['bank_reference'])],
            'SHORTFALL_ADVANCE'=>[$line($advance(),$amount,0,'Uang muka tambahan '. $s['request_number']),
                $line($bank(),0,$amount,'Tambahan dana terkonfirmasi '.$s['bank_reference'])],
            'SURPLUS_REFUND'=>[$line($bank(),$amount,0,'Dana kembali terverifikasi '.$s['bank_reference']),
                $line($advance(),0,$amount,'Pengembalian sisa uang muka '.$s['request_number'])],
            'REALIZATION'=>$this->realizationLines($s,$line,$advance()),
            'REIMBURSE_AP'=>[$line($this->mapping($c,$o,$s['category_code']==='ASSET'?'REALIZED_ASSET':'REALIZED_EXPENSE'),$amount,0,'Biaya/aset Reimburse '.$s['request_number']),
                $line($payable(),0,$amount,'Hutang Reimburse '.$s['request_number'])],
            'REIMBURSE_PAY'=>[$line($payable(),$amount,0,'Pelunasan Reimburse '.$s['request_number']),
                $line($bank(),0,$amount,'Transfer Reimburse '.$s['bank_reference'])],
            default=>throw new InvalidArgumentException('PO commitment bukan jurnal GL.'),
        };
        $debitAccounts=[];$creditAccounts=[];
        foreach($result as $row){
            if(self::cents((string)$row['debit'])>0)$debitAccounts[]=$row['v11_coa_id'];
            if(self::cents((string)$row['credit'])>0)$creditAccounts[]=$row['v11_coa_id'];
        }
        if(array_intersect($debitAccounts,$creditAccounts))
            throw new InvalidArgumentException('Akun debit dan kredit pada transaksi yang sama tidak boleh sama.');
        if($legacyBridge)$this->bridge->prepare($c,$o,$result);
        return $result;
    }
    private function realizationLines(array $s,callable $line,string $advance):array
    {
        $company=$s['company_code'];$outlet=$s['outlet_id'];$amount=self::cents($s['amount']);
        $vat=self::cents($s['vat']??'0.00');$net=$amount-$vat;
        $result=[];
        if($net>0)$result[]=$line($this->mapping($company,$outlet,$s['category_code']==='ASSET'?'REALIZED_ASSET':'REALIZED_EXPENSE'),$net,0,'Realisasi biaya/aset '.$s['request_number']);
        if($vat>0)$result[]=$line($this->mapping($company,$outlet,'VAT_INPUT'),$vat,0,'PPN Masukan '.$s['request_number']);
        $result[]=$line($advance,0,$amount,'Penyelesaian uang muka '.$s['request_number']);
        return $result;
    }

    private function assertBankReferenceFree(array $s,?string $excludeGp=null):void
    {
        if(empty($s['bank_reference']))return;
        $q=DB::table('finance_general_postings')->where('company_code',$s['company_code'])
            ->where('reference_no',$s['bank_reference'])->whereIn('status',['DRAFT','POSTED']);
        if($excludeGp)$q->where('id','<>',$excludeGp);
        if($q->exists())throw new InvalidArgumentException('Referensi bank sudah tercantum pada General Posting lain. Reconcile Bank Out/legacy terlebih dahulu.');
    }

    private function prerequisite(string $id,string $stage):void
    {
        $must=match($stage){'REALIZATION','SURPLUS_REFUND','SHORTFALL_ADVANCE'=>['ADVANCE'],
            'REIMBURSE_PAY'=>['REIMBURSE_AP'],default=>[]};
        if($stage==='REALIZATION'){
            $classification=(string)DB::table('pur_v2_realizations')->where('request_id',$id)->value('classification');
            if($classification==='KURANG')$must[]='SHORTFALL_ADVANCE';
            if($classification==='LEBIH')$must[]='SURPLUS_REFUND';
            if(!in_array($classification,['SESUAI','KURANG','LEBIH'],true))
                throw new InvalidArgumentException('Klasifikasi realisasi belum final.');
        }
        foreach($must as $priorStage){
            $prior=DB::table(self::EVENTS)->where('request_id',$id)->where('stage',$priorStage)->lockForUpdate()->first();
            if(!$prior||$prior->status!=='POSTED'||!$prior->general_posting_id)
                throw new InvalidArgumentException("Jurnal {$priorStage} wajib POSTED sebelum {$stage} dibuat.");
        }
    }
    public function preview(string $id,string $stage):array
    {
        $this->assertReady();$s=$this->source($id,$stage);
        $old=DB::table(self::EVENTS)->where('request_id',$id)->where('stage',$stage)->first();
        $s['fingerprint']=$this->fingerprint($s);
        $prerequisiteError=null;
        try{$this->prerequisite($id,$stage);}
        catch(InvalidArgumentException $e){$prerequisiteError=$e->getMessage();}
        return ['source'=>$s,'lines'=>$stage==='PO_COMMITMENT'?[]:$this->lines($s),
            'existing'=>$old?['id'=>$old->id,'status'=>$old->status,'general_posting_id'=>$old->general_posting_id,'fingerprint_matches'=>$old->source_fingerprint===$s['fingerprint']]:null,
            'prerequisite_ready'=>$prerequisiteError===null,'prerequisite_message'=>$prerequisiteError,
            'notice'=>$stage==='PO_COMMITMENT'?'PO adalah komitmen non-ledger, bukan hutang final.':'Preview belum memposting ke GL; semua tahap menjadi DRAFT.'];
    }
    public function stage(string $id,string $stage,?string $actor,string $reason):array
    {
        $this->assertReady();
        if($stage!=='PO_COMMITMENT'
            &&app(\App\Services\Finance\FinanceF15ALocalGpWriterService::class)->isActive()&&!$this->hf03Enabled())
            throw new InvalidArgumentException('F15-A lokal aktif: draft I14 bridge I10 diblokir sampai opt-in HF03.');
        if(mb_strlen(trim($reason))<10||mb_strlen($reason)>1000)throw new InvalidArgumentException('Catatan review I14 minimal 10 dan maksimal 1000 karakter.');
        return DB::transaction(function()use($id,$stage,$actor,$reason):array{
            $s=$this->source($id,$stage,true);$hash=$this->fingerprint($s);
            $old=DB::table(self::EVENTS)->where('request_id',$id)->where('stage',$stage)->lockForUpdate()->first();
            if($old&&$old->status!=='CANCELLED'){
                if(!hash_equals((string)$old->source_fingerprint,$hash))
                    throw new InvalidArgumentException('Sumber berubah sejak draft; review dan koreksi terlebih dahulu.');
                return ['id'=>$old->id,'general_posting_id'=>$old->general_posting_id,'status'=>$old->status,'idempotent'=>true];
            }
            $this->prerequisite($id,$stage);
            $this->assertBankReferenceFree($s);
            if(!empty($s['bank_reference']) && DB::table(self::EVENTS)->where('company_code',$s['company_code'])
                ->where('bank_reference',$s['bank_reference'])->whereIn('status',['DRAFT','POSTED'])
                ->where('request_id','<>',$id)->exists())throw new InvalidArgumentException('Referensi mutasi bank sudah digunakan pada request lain untuk PT ini.');
            $eventId=(string)($old?->id??Str::ulid());$gpId=null;
            if($stage!=='PO_COMMITMENT'){
                $native=$this->hf03Enabled();
                if($native)$this->hf03AssertNoI20Overlap($id);
                $lines=$this->lines($s,!$native);
                $gpData=['company_code'=>$s['company_code'],'outlet_id'=>$s['outlet_id'],
                    'source_module'=>'BIAYA','source_identity'=>'PRV2-I14:'.$id.':'.$stage,
                    'business_date'=>$s['business_date'],'reference_no'=>$s['bank_reference']??$s['request_number'],
                    'marking'=>'UNMARKING','description'=>'ERP V11 '.$stage.' / '.$s['request_number'],
                    'lines'=>$lines];
                if($native){
                    $identity='ERP_F15A_HF03_I14:'.$stage.':'.strtoupper($eventId);
                    $gp=$this->general->stageNativeV11System(array_replace($gpData,[
                        'source_code'=>'ERP11_BIAYA','source_identity'=>$identity,
                        'source_key'=>'ERP11:'.$s['company_code'].':'.($s['outlet_id']?:'PT').':BIAYA:'.hash('sha256',$identity),
                        'journal_date'=>$s['business_date'],
                        'metadata'=>['f15a_hf03'=>['source_identity'=>$identity,'module'=>'I14','stage'=>$stage,'source_row_id'=>$eventId,'source_fingerprint'=>$hash]],
                    ]),$lines,$actor);
                }else $gp=$this->bridge->stage($gpData,$actor);
                $gpId=(string)($gp['general_posting_id']??'');
                if(!$gpId)throw new InvalidArgumentException('General Posting I10 tidak membuat draft.');
            }
            $row=['general_posting_id'=>$gpId,'company_code'=>$s['company_code'],'outlet_id'=>$s['outlet_id'],
                'status'=>$stage==='PO_COMMITMENT'?'COMMITMENT':'DRAFT',
                'source_fingerprint'=>$hash,'amount'=>$s['amount'],'business_date'=>$s['business_date'],
                'bank_reference'=>$s['bank_reference']??null,
                'source_snapshot'=>json_encode($s,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
                'created_by_user_id'=>$actor,'review_reason'=>trim($reason),
                'evidence_confirmed_at'=>now(),'legacy_checked_at'=>now(),'updated_at'=>now()];
            if($old)DB::table(self::EVENTS)->where('id',$eventId)->update($row);
            else DB::table(self::EVENTS)->insert(['id'=>$eventId,'request_id'=>$id,'stage'=>$stage,'created_at'=>now()]+$row);
            return ['id'=>$eventId,'general_posting_id'=>$gpId,'status'=>$row['status'],'idempotent'=>false];
        },3);
    }

    public function listing(string $company,array $allowedOutlets,bool $corporate,int $perPage=25):array
    {
        $this->assertReady();
        $q=DB::table('pur_v2_requests as r')->leftJoin(self::EVENTS.' as e',function($j){$j->on('e.request_id','=','r.id');})
            ->leftJoin('pur_v2_realizations as realization','realization.request_id','=','r.id')
            ->leftJoin('pur_v2_disbursements as disb','disb.request_id','=','r.id')
            ->leftJoin('pur_v2_reimbursements as reimb','reimb.request_id','=','r.id')
            ->where('r.company_code',$company)
            ->where(fn($q)=>$q->whereIn('r.outlet_id',$allowedOutlets)->when($corporate,fn($q)=>$q->orWhereNull('r.outlet_id')))
            ->whereIn('r.mode',['PENGAJUAN','REIMBURSE'])
            ->orderByDesc('r.created_at');
        return ['items'=>$q->limit(min(100,max(10,$perPage)))->get(['r.id','r.request_number','r.mode','r.status','r.company_code',
            'r.outlet_id','r.source_chamber','r.category_code','e.stage','e.status as posting_status','e.general_posting_id',
            'realization.classification','realization.actual_total','realization.difference_amount',
            'disb.amount as released_amount','reimb.total_paid as reimbursement_total'])
            ->map(fn($r)=>(array)$r)->all()];
    }

    private function eventForGeneral(object $g,bool $lock=false):?object
    {
        if(!Schema::hasTable(self::EVENTS))return null;
        $q=DB::table(self::EVENTS)->where('general_posting_id',$g->id);
        if($lock)$q->lockForUpdate();
        return $q->first();
    }
    public function beforeGeneralPost(object $g):void
    {
        $e=$this->eventForGeneral($g,true);if(!$e)return;
        $this->assertReady();
        if($e->status!=='DRAFT')throw new InvalidArgumentException('I14 event bukan DRAFT.');
        $s=$this->source((string)$e->request_id,(string)$e->stage,true);
        if(!hash_equals((string)$e->source_fingerprint,$this->fingerprint($s)))
            throw new InvalidArgumentException('Bukti/approval berubah; batalkan draft dan lakukan review I14.');
        if((string)$g->company_code!==(string)$s['company_code']
            ||(string)($g->outlet_id??'')!==(string)($s['outlet_id']??''))
            throw new InvalidArgumentException('General Posting telah berpindah PT/outlet dari sumber PRv2.');
        if(in_array($s['stage'],['SHORTFALL_ADVANCE','SURPLUS_REFUND','REIMBURSE_PAY'],true)
            &&(string)$g->reference_no!==(string)$s['bank_reference'])
            throw new InvalidArgumentException('Referensi bank General Posting harus sama dengan bukti I27.');
        $this->prerequisite((string)$e->request_id,(string)$e->stage);
        $this->assertBankReferenceFree($s,(string)$g->id);
        $this->assertFinancialLines($g,$s);
    }
    private function assertFinancialLines(object $g,array $s):void
    {
        // Finance may reclassify expense debit, but bank, advance, payable and gross must stay tied to proof.
        $preview=$this->general->previewOne((string)$g->id);
        $amount=self::cents($s['amount'],false);
        $dr=0;$cr=0;$actual=[];
        foreach($preview['lines'] as $ln){
            $id=(string)$ln['account_id'];
            $d=self::cents((string)$ln['debit']);$c=self::cents((string)$ln['credit']);
            if($d>0&&$c>0)throw new InvalidArgumentException('Tidak boleh debit dan kredit pada baris yang sama.');
            $actual[$id][0]=($actual[$id][0]??0)+$d;
            $actual[$id][1]=($actual[$id][1]??0)+$c;
            $dr+=$d;$cr+=$c;
        }
        if($dr!==$amount||$cr!==$amount)throw new InvalidArgumentException('Total debit/kredit I14 harus sama dengan bukti sumber hingga sen.');
        $v11=$this->bridge->prepare((string)$g->company_code,$g->outlet_id?:null,$this->lines($s));
        $critical=[];foreach($v11['lines'] as $line){$id=(string)$line['account_id'];
            $d=self::cents((string)$line['debit']);$c=self::cents((string)$line['credit']);
            $lockedVat= $s['stage']==='REALIZATION' && self::cents($s['vat']??'0.00')>0
                && $d>0 && (string)$line['v11_coa_id']===$this->mapping((string)$g->company_code,$g->outlet_id?:null,'VAT_INPUT');
            if(($s['stage']==='REALIZATION'&&$c>0)||($s['stage']==='REIMBURSE_AP'&&$c>0) || $lockedVat
                ||in_array($s['stage'],['ADVANCE','SHORTFALL_ADVANCE','SURPLUS_REFUND','REIMBURSE_PAY'],true)){
                $critical[$id]=[$d,$c];
            }
        }
        foreach($critical as $id=>$pair)if(($actual[$id]??[0,0])!==$pair)
            throw new InvalidArgumentException('Akun dan nilai bank/uang muka/hutang telah berubah dari bukti sumber.');
        foreach($actual as $id=>$pair){
            if(isset($critical[$id]))continue;
            if($pair[1]!==0||$pair[0]===0)throw new InvalidArgumentException('Alokasi debit harus positif dan tanpa kredit tambahan.');
            $type=DB::table('finance_chart_of_accounts')->where('id',$id)->value('account_type');
            if(!in_array($type,['EXPENSE','OTHER_EXPENSE','ASSET'],true))
                throw new InvalidArgumentException('Alokasi debit hanya dapat menggunakan akun expense atau asset yang sudah dipetakan.');
        }
    }
    public function afterGeneralPost(object $g,string $journalId,?string $actor):void
    {
        $e=$this->eventForGeneral($g,true);if(!$e)return;
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'POSTED','posted_journal_id'=>$journalId,
            'reversal_journal_id'=>null,'updated_at'=>now()]);
    }
    public function beforeGeneralReopen(object $g):void
    {
        $e=$this->eventForGeneral($g,true);if(!$e)return;
        $down=match($e->stage){'ADVANCE'=>['SHORTFALL_ADVANCE','SURPLUS_REFUND','REALIZATION'],
            'SHORTFALL_ADVANCE','SURPLUS_REFUND'=>['REALIZATION'],
            'REIMBURSE_AP'=>['REIMBURSE_PAY'],default=>[]};
        if($down&&DB::table(self::EVENTS)->where('request_id',$e->request_id)->whereIn('stage',$down)
            ->whereIn('status',['DRAFT','POSTED'])->exists())
            throw new InvalidArgumentException('Reversal tahapan sebelumnya memerlukan pembatalan/reversal jurnal turunan terlebih dahulu.');
    }
    public function afterGeneralReopen(object $g,string $reversalId,?string $actor):void
    {
        $e=$this->eventForGeneral($g,true);if(!$e)return;
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'DRAFT','reversal_journal_id'=>$reversalId,'updated_at'=>now()]);
    }
    public function beforeGeneralDelete(object $g):void
    {
        $e=$this->eventForGeneral($g,true);if(!$e)return;
        if($e->status!=='DRAFT'||$e->posted_journal_id||$e->reversal_journal_id)
            throw new InvalidArgumentException('Hanya draft I14 yang belum pernah posted dapat dihapus. Jurnal yang sudah memiliki reversal wajib mempertahankan audit trail.');
        $this->beforeGeneralReopen($g);
        DB::table(self::EVENTS)->where('id',$e->id)->update(['status'=>'CANCELLED','general_posting_id'=>null,'updated_at'=>now()]);
    }

    public function hf03Enabled():bool
    {
        return app(\App\Services\Finance\FinanceF15ALocalGpWriterService::class)
            ->laneStatus()['payroll_purchasing_domain_enabled'];
    }

    /** Full PRv2 source/proof revalidation while keeping PT IDs outside legacy FKs. */
    public function hf03Evidence(object $gp,object $event,string $action):array
    {
        if($event->stage==='PO_COMMITMENT')throw new InvalidArgumentException('PO commitment tidak boleh dipost ke ledger.');
        $this->hf03AssertNoI20Overlap((string)$event->request_id);
        $s=$this->source((string)$event->request_id,(string)$event->stage,true);
        if(!hash_equals((string)$event->source_fingerprint,$this->fingerprint($s))
            ||(string)$s['company_code']!==(string)$gp->company_code
            ||(string)($s['outlet_id']??'')!==(string)($gp->outlet_id??'')
            ||(string)$gp->business_date!==(string)$s['business_date'])
            throw new InvalidArgumentException('Source I14 proof/approval/period/FT berubah sejak DRAFT.');
        $this->prerequisite((string)$event->request_id,(string)$event->stage);
        $this->assertBankReferenceFree($s,(string)$gp->id);
        if($action==='reverse')$this->beforeGeneralReopen($gp);
        return ['lines'=>$this->lines($s,false),'fingerprint'=>$this->fingerprint($s)];
    }

    private function hf03AssertNoI20Overlap(string $requestId):void
    {
        // F08 I20B/C/D is a distinct, already-native Purchasing workflow.
        // Never let a new I14 event re-recognize any part of that request.
        foreach(['erp_ra_i20b_po_accrual_links','erp_ra_i20c_transfer_gp_links','erp_ra_i20d_gp_links'] as $table){
            if(!Schema::hasTable($table))
                throw new InvalidArgumentException('Inventaris I20 Purchasing belum tersedia; I14 HF03 fail-closed.');
            if(DB::table($table)->where('request_id',$requestId)->exists())
                throw new InvalidArgumentException('Dokumen sudah berada pada jalur Purchasing native I20. I14 HF03 tidak boleh menggandakan pengakuan akuntansi.');
        }
    }
    public function assertNoV11Mix(string $requestId):void
    {
        if(Schema::hasTable(self::EVENTS)&&DB::table(self::EVENTS)->where('request_id',$requestId)
            ->whereIn('status',['DRAFT','POSTED'])->exists())
            throw new InvalidArgumentException('Dokumen sudah menggunakan jurnal ERP V11 I14. Jangan gunakan settlement auto-post legacy.');
    }
}
