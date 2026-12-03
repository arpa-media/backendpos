<?php

namespace App\Services\ErpV11;

use App\Services\Finance\FinanceF03V11GpDraftSnapshotService;
use App\Services\Finance\FinanceGeneralPostingService;
use App\Support\Finance\FinanceScopeResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Manual journals / template only. Depreciation & recurring stay intentionally inactive. */
final class I19ManualJournalService
{
    public function __construct(
        private readonly FinanceF03V11GpDraftSnapshotService $snapshots,
        private readonly FinanceGeneralPostingService $general,
        private readonly FinanceScopeResolver $scope,
    ) {}

    public function ready(): void
    {
        foreach (['finance_v11_company_coas','finance_f03_gp_v11_draft_lines',
            'finance_general_postings','finance_v11_i19_manual_templates',
            'finance_v11_i19_template_audits','finance_v11_i19_manual_events'] as $t) {
            if (!Schema::hasTable($t)) throw new InvalidArgumentException('Migration I19 belum dijalankan: '.$t);
        }
        foreach (['purpose','tax_period','tax_type','reference_no','document_checked'] as $column) {
            if (!Schema::hasColumn('finance_v11_i19_manual_events',$column))
                throw new InvalidArgumentException('Migration F12-C belum dijalankan: '.$column);
        }
    }

    public function listTemplates(string $company): array
    {
        $this->ready();
        return DB::table('finance_v11_i19_manual_templates')->where('company_code',$company)
            ->orderBy('code')->limit(200)->get()->map(fn($r)=>$this->present($r))->all();
    }

    private function present(object $row): array
    {
        $r=(array)$row;
        $r['lines']=$this->decode($r['lines']);
        $r['is_active']=(bool)$r['is_active'];
        $r['hash']=$this->templateHash($row);
        return $r;
    }

    private function decode(mixed $value): array
    {
        if (is_array($value)) return $value;
        $decoded=json_decode((string)$value,true);
        return is_array($decoded)?$decoded:[];
    }

    private function templateHash(object $row): string
    {
        return hash('sha256',implode('|',[(string)$row->id,(string)$row->company_code,(string)$row->version,
            (string)$row->is_active,(string)$row->scope_type,(string)$row->default_marking,(string)$row->lines]));
    }

    private function normalizedTemplateLines(string $company, array $lines): array
    {
        if (count($lines)<2 || count($lines)>40) throw new InvalidArgumentException('Template harus mempunyai 2–40 baris.');
        $entries=[];
        foreach ($lines as $line) {
            if (!is_array($line)) throw new InvalidArgumentException('Format baris template tidak valid.');
            $side=strtoupper(trim((string)($line['side']??'')));
            $entries[]=[
                'v11_coa_id'=>trim((string)($line['v11_coa_id']??'')),
                'side'=>$side,
                'percent_bp'=>I19ManualJournalMath::percentBasisPoints($line['percent']??null),
                'memo'=>mb_substr(trim((string)($line['memo']??'')),0,2000),
            ];
        }
        I19ManualJournalMath::assertPercentBalance($entries);
        $sample=I19ManualJournalMath::buildLines($entries,10000);
        DB::transaction(fn()=>$this->snapshots->prepare($company,$sample));
        return $entries;
    }

    public function saveTemplate(string $company,array $d,?string $actor,?string $id=null): array
    {
        $this->ready();
        $lines=$this->normalizedTemplateLines($company,$d['lines']);
        $code=strtoupper(trim((string)$d['code']));
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{2,49}$/D',$code)) throw new InvalidArgumentException('Kode template 3–50 karakter (A-Z, 0-9, - atau _).');
        $name=trim((string)$d['name']);
        if ($name==='') throw new InvalidArgumentException('Nama template wajib.');
        $scope=(string)($d['scope_type']??'BOTH');
        if (!in_array($scope,['BOTH','OUTLET','CHAMBER'],true)) throw new InvalidArgumentException('Scope template tidak valid.');
        $marking=(string)($d['default_marking']??'UNMARKING');
        if (!in_array($marking,['MARKING','UNMARKING'],true)) throw new InvalidArgumentException('Marking template tidak valid.');
        return DB::transaction(function()use($company,$code,$name,$scope,$marking,$lines,$d,$actor,$id):array {
            $table=DB::table('finance_v11_i19_manual_templates');
            $before=$id?$table->where('id',$id)->lockForUpdate()->first():null;
            if ($id && (!$before || $before->company_code!==$company)) throw new InvalidArgumentException('Template tidak ditemukan untuk PT ini.');
            if ($before && $this->templateHash($before)!==($d['expected_hash']??'')) throw new InvalidArgumentException('Template berubah di server. Muat ulang sebelum menyimpan.');
            if (DB::table('finance_v11_i19_manual_templates')->where('company_code',$company)->where('code',$code)->when($id,fn($q)=>$q->where('id','!=',$id))->exists()) {
                throw new InvalidArgumentException('Kode template telah digunakan PT ini.');
            }
            $newId=$id?: (string)Str::ulid();
            $payload=[
                'company_code'=>$company,'code'=>$code,'name'=>$name,'description'=>trim((string)($d['description']??''))?:null,
                'scope_type'=>$scope,'default_marking'=>$marking,
                'lines'=>json_encode($lines,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
                'is_active'=>(bool)($d['is_active']??true),'version'=>$before?((int)$before->version+1):1,
                'updated_by'=>$actor,'updated_at'=>now(),
            ];
            if ($before) DB::table('finance_v11_i19_manual_templates')->where('id',$id)->update($payload);
            else DB::table('finance_v11_i19_manual_templates')->insert($payload+['id'=>$newId,'created_by'=>$actor,'created_at'=>now()]);
            $after=DB::table('finance_v11_i19_manual_templates')->where('id',$newId)->first();
            $this->audit($newId,$before?'UPDATE':'CREATE',$before?(array)$before:null,(array)$after,$actor);
            return $this->present($after);
        },3);
    }

    public function deactivate(string $company,string $id,string $expectedHash,?string $actor): array
    {
        $this->ready();
        return DB::transaction(function()use($company,$id,$expectedHash,$actor):array {
            $r=DB::table('finance_v11_i19_manual_templates')->where('id',$id)->where('company_code',$company)->lockForUpdate()->first();
            if (!$r) throw new InvalidArgumentException('Template tidak ditemukan.');
            if ($this->templateHash($r)!==$expectedHash) throw new InvalidArgumentException('Template berubah. Refresh sebelum nonaktifkan.');
            if ($r->is_active) {
                DB::table('finance_v11_i19_manual_templates')->where('id',$id)->update(['is_active'=>false,'version'=>(int)$r->version+1,'updated_by'=>$actor,'updated_at'=>now()]);
                $this->audit($id,'DEACTIVATE',(array)$r,(array)DB::table('finance_v11_i19_manual_templates')->where('id',$id)->first(),$actor);
            }
            return $this->present(DB::table('finance_v11_i19_manual_templates')->where('id',$id)->first());
        },3);
    }

    private function audit(string $id,string $action,?array $before,?array $after,?string $actor): void
    {
        DB::table('finance_v11_i19_template_audits')->insert([
            'id'=>(string)Str::ulid(),'template_id'=>$id,'action'=>$action,
            'before_value'=>$before?json_encode($before,JSON_THROW_ON_ERROR):null,
            'after_value'=>$after?json_encode($after,JSON_THROW_ON_ERROR):null,
            'actor_id'=>$actor,'created_at'=>now(),
        ]);
    }

    private function templateLines(string $company,?string $outlet,?string $templateId,?string $hash,mixed $amount): array
    {
        if (!$templateId) throw new InvalidArgumentException('ID template wajib.');
        $t=DB::table('finance_v11_i19_manual_templates')->where('id',$templateId)->where('company_code',$company)->first();
        if (!$t || !$t->is_active) throw new InvalidArgumentException('Template tidak aktif atau PT tidak cocok.');
        if ($this->templateHash($t)!==$hash) throw new InvalidArgumentException('Versi template berubah. Preview ulang.');
        if ($t->scope_type==='OUTLET' && !$outlet) throw new InvalidArgumentException('Template khusus outlet membutuhkan outlet.');
        if ($t->scope_type==='CHAMBER' && $outlet) throw new InvalidArgumentException('Template khusus PT/chamber tidak boleh memakai outlet.');
        $lines=I19ManualJournalMath::buildLines($this->decode($t->lines),I19ManualJournalMath::toCents($amount));
        return [$lines,$t];
    }

    /** Classification records user-reviewed evidence, not automatic tax calculation. */
    private function purposeProof(array $d, array $lines): array
    {
        $purpose=strtoupper(trim((string)($d['posting_purpose']??'MANUAL')));
        if (!in_array($purpose,['MANUAL','TAX','OPERATIONAL'],true))
            throw new InvalidArgumentException('Jenis jurnal manual tidak dikenal.');
        $reference=trim((string)($d['reference_no']??''));
        $checked=(bool)($d['document_checked']??false);
        $taxType=strtoupper(trim((string)($d['tax_type']??'')));
        $period=trim((string)($d['tax_period']??''));
        $taxCoa=trim((string)($d['tax_coa_id']??''));
        if ($purpose!=='MANUAL' && (strlen($reference)<5 || !$checked))
            throw new InvalidArgumentException('Pajak/operasional memerlukan referensi dokumen dan konfirmasi pemeriksaan sumber.');
        if ($purpose==='TAX') {
            if (!in_array($taxType,['PPN_MASUKAN','PPN_KELUARAN','PPH_POTONG','PPH_SETOR','PENYESUAIAN'],true)
                || !preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D',$period))
                throw new InvalidArgumentException('Jenis dan periode pajak YYYY-MM wajib diisi.');
            if ($taxCoa==='' || !in_array($taxCoa,array_map(fn($l)=>(string)($l['v11_coa_id']??''),$lines),true))
                throw new InvalidArgumentException('Pilih akun pajak V11 yang muncul pada baris debit/kredit.');
            $account=DB::table('finance_v11_company_coas')->where('company_code',$d['company_code'])
                ->where('id',$taxCoa)->where('is_active',true)->where('is_postable',true)
                ->where('is_header',false)->first(['account_type']);
            if (!$account || !in_array(strtoupper((string)$account->account_type),['ASSET','LIABILITY'],true))
                throw new InvalidArgumentException('Akun pajak wajib aset pajak atau utang pajak pada CoA V11 PT.');
        } elseif ($taxType!=='' || $period!=='' || $taxCoa!=='') {
            throw new InvalidArgumentException('Atribut pajak hanya untuk jurnal kategori Pajak.');
        }
        return [
            'purpose'=>$purpose,'reference_no'=>$reference,
            'document_checked'=>$checked,'tax_type'=>$purpose==='TAX'?$taxType:null,
            'tax_period'=>$purpose==='TAX'?$period:null,
            'tax_coa_id'=>$purpose==='TAX'?$taxCoa:null,
        ];
    }

    public function preview(array $d,string $actor): array
    {
        $this->ready();
        $company=$d['company_code'];$outlet=$d['outlet_id']??null;
        if (($d['entry_mode']??'MANUAL')==='TEMPLATE') {
            [$lines,$template]=$this->templateLines($company,$outlet,$d['template_id']??null,$d['template_hash']??null,$d['amount']??null);
            $templateId=(string)$template->id;
            $templateHash=$this->templateHash($template);
        } else {
            $lines=$d['lines']??[];$templateId=null;$templateHash=null;
        }
        $this->scope->resolve($company,$outlet);
        $proof=$this->purposeProof($d,$lines);
        $check=DB::transaction(fn()=>$this->snapshots->prepare($company,$lines));
        $canonical=$this->canonical($d,$lines,$templateId,$templateHash,$actor);
        $key=(string)config('app.key');
        if (strlen($key)<12) throw new InvalidArgumentException('APP_KEY belum dikonfigurasi.');
        return [
            'lines'=>array_map(static fn(array $l):array=>[
                'v11_coa_id'=>$l['company_coa_id'],'account_code'=>$l['account_code'],
                'account_name'=>$l['account_name'],'debit'=>$l['debit'],
                'credit'=>$l['credit'],'description'=>$l['description'],
            ],$check['lines']),
            'total_debit'=>$check['total_debit'],'total_credit'=>$check['total_credit'],
            'template_id'=>$templateId,'template_hash'=>$templateHash,'purpose'=>$proof,
            'preview_token'=>hash_hmac('sha256',json_encode($canonical,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$key),
            'status'=>'DRAFT_ONLY',
        ];
    }

    private function canonical(array $d,array $lines,?string $templateId,?string $hash,string $actor): array
    {
        return [
            'actor'=>$actor,'company_code'=>$d['company_code'],'outlet_id'=>$d['outlet_id']??null,
            'entry_mode'=>$d['entry_mode']??'MANUAL','template_id'=>$templateId,'template_hash'=>$hash,
            'client_request_id'=>(string)$d['client_request_id'],
            'business_date'=>$d['business_date'],'journal_date'=>$d['journal_date']??$d['business_date'],
            'marking'=>$d['marking']??'UNMARKING','reference_no'=>trim((string)($d['reference_no']??'')),
            'description'=>trim((string)$d['description']),
            'purpose'=>$this->purposeProof($d,$lines),'lines'=>$lines,
        ];
    }

    public function stage(array $d,string $actor): array
    {
        $this->ready();
        return DB::transaction(function()use($d,$actor):array {
            $company=$d['company_code'];
            $requestId=$d['client_request_id'];
            // Two-stage verification: any account, amount, date, template version or description change requires a fresh preview.
            $preview=$this->preview($d,$actor);
            if (!hash_equals($preview['preview_token'],(string)($d['preview_token']??''))) throw new InvalidArgumentException('Preview sudah berubah. Lakukan preview ulang sebelum menyimpan.');
            $outlet=$d['outlet_id']??null;
            $lines=($d['entry_mode']??'MANUAL')==='TEMPLATE'
                ?$this->templateLines($company,$outlet,$d['template_id']??null,$d['template_hash']??null,$d['amount']??null)[0]
                :$d['lines'];
            $proof=$this->purposeProof($d,$lines);
            if (!in_array($company,['BKJB','MDMF'],true))
                throw new InvalidArgumentException('PT APB belum disertifikasi untuk GP V11 DRAFT.');
            $identity='ERP_F12C_MANUAL:'.$proof['purpose'].':'.hash('sha256',implode('|',[$company,$actor,$requestId]));
            $sourceKey='ERP11:'.$company.':'.($outlet?:'PT').':MANUAL:'.hash('sha256',$identity);
            $existingEvent=DB::table('finance_v11_i19_manual_events')
                ->where('company_code',$company)->where('client_request_id',$requestId)
                ->lockForUpdate()->first();
            if ($proof['purpose']!=='MANUAL') {
                $duplicate=DB::table('finance_general_postings')
                    ->where('company_code',$company)->where('reference_no',$proof['reference_no'])
                    ->whereIn('status',['DRAFT','POSTED'])
                    ->where('source_key','!=',$sourceKey)->lockForUpdate()->exists();
                if ($duplicate)
                    throw new InvalidArgumentException('Referensi sudah dipakai jurnal GP aktif. Periksa sumber agar pajak/biaya tidak dua kali.');
            }
            $result=$this->general->stageNativeV11System([
                'source_key'=>$sourceKey,'source_code'=>'ERP11_MANUAL',
                'source_module'=>'MANUAL_JOURNAL','source_identity'=>$identity,
                'company_code'=>$company,'outlet_id'=>$outlet,
                'business_date'=>$d['business_date'],'journal_date'=>$d['journal_date']??$d['business_date'],
                'marking'=>$d['marking']??'UNMARKING','reference_no'=>$proof['reference_no']?:null,
                'description'=>trim((string)$d['description']),
                'metadata'=>['purpose'=>$proof['purpose'],'tax_period'=>$proof['tax_period'],
                    'tax_type'=>$proof['tax_type'],'tax_coa_id'=>$proof['tax_coa_id'],
                    'document_checked'=>$proof['document_checked'],
                    'actor_id'=>$actor,'client_request_id'=>$requestId,'gl_posted'=>false],
            ],$lines,$actor);
            $postingId=(string)($result['general_posting_id']??'');
            if ($postingId==='' || ($result['status']??'')!=='DRAFT')
                throw new InvalidArgumentException('GP V11 DRAFT tidak berhasil dibentuk.');
            if ($existingEvent) {
                if ($postingId!==(string)$existingEvent->posting_id || !($result['idempotent']??false))
                    throw new InvalidArgumentException('Referensi request sudah ada dengan jurnal lain. Jangan menimpa histori.');
                return $result+['template_id'=>$preview['template_id'],
                    'posting_link'=>'/finance/general-posting','status'=>'DRAFT'];
            }
            if (($result['idempotent']??false)===true)
                throw new InvalidArgumentException('GP draft sudah ada tanpa histori I19 yang valid; audit terlebih dahulu.');
            $tid=$preview['template_id'];
            $templateVersion=$tid?(int)DB::table('finance_v11_i19_manual_templates')->where('id',$tid)->value('version'):null;
            DB::table('finance_v11_i19_manual_events')->insert([
                'id'=>(string)Str::ulid(),'posting_id'=>$postingId,'template_id'=>$tid,
                'template_version'=>$templateVersion,'template_snapshot_sha256'=>$preview['template_hash'],
                'company_code'=>$company,'outlet_id'=>$outlet,'marking'=>$d['marking']??'UNMARKING',
                'business_date'=>$d['business_date'],'client_request_id'=>$requestId,'actor_id'=>$actor,
                'purpose'=>$proof['purpose'],'tax_type'=>$proof['tax_type'],'tax_period'=>$proof['tax_period'],
                'reference_no'=>$proof['reference_no']?:null,'document_checked'=>$proof['document_checked'],
                'created_at'=>now(),
            ]);
            return $result+['template_id'=>$tid,'posting_link'=>'/finance/general-posting','status'=>'DRAFT'];
        },3);
    }

    public function listEvents(string $company,array $outlets,bool $corporate): array
    {
        $this->ready();
        return DB::table('finance_v11_i19_manual_events as e')
            ->leftJoin('finance_general_postings as g','g.id','=','e.posting_id')
            ->leftJoin('finance_v11_i19_manual_templates as t','t.id','=','e.template_id')
            ->where('e.company_code',$company)
            ->where(function($q)use($outlets,$corporate):void {
                if ($outlets) $q->whereIn('e.outlet_id',$outlets);
                if ($corporate) {if ($outlets) $q->orWhereNull('e.outlet_id');else $q->whereNull('e.outlet_id');}
                elseif (!$outlets)$q->whereRaw('1=0');
            })
            ->orderByDesc('e.created_at')->limit(50)
            ->get(['e.id','e.posting_id','e.business_date','e.marking','e.template_version',
                'e.purpose','e.reference_no','e.tax_type','e.tax_period','e.document_checked',
                't.code as template_code','g.status','g.posting_no','g.description','g.amount','g.posting_version'])
            ->map(function($r){$row=(array)$r;$row['status']=$row['status']?:'DELETED_DRAFT';return $row;})->all();
    }
}
