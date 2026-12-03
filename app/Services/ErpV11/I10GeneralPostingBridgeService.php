<?php

namespace App\Services\ErpV11;

use App\Services\Finance\FinanceGeneralPostingService;
use App\Support\Finance\FinanceScopeResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * ERP V11 I10: CoA-PT -> legacy GL controlled bridge.
 * The ONLY economic journal writer remains FinanceGeneralPostingService.
 * New V11 documents are ALWAYS DRAFT; no implicit posting or silent account fallback.
 */
final class I10GeneralPostingBridgeService
{
    public const MODULES = ['PENJUALAN','BIAYA','HPP','PERSEDIAAN','PAYROLL','SETTLEMENT','TRANSFER','MANUAL','OTHER'];

    public function __construct(
        private readonly FinanceGeneralPostingService $general,
        private readonly FinanceScopeResolver $scopeResolver,
    ) {}

    public function assertReady(): void
    {
        foreach (['finance_v11_company_coas','finance_v11_i10_coa_gl_bridges','finance_general_postings','finance_chart_of_accounts'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException("I10 requires table {$table}. Run I08/I09/I10 migrations.");
        }
    }

    public function options(string $company): array
    {
        $this->assertReady();
        $company = strtoupper($company);
        if (!in_array($company,['BKJB','MDMF','APB'],true)) throw new InvalidArgumentException('PT tidak dikenal.');
        $accounts = DB::table('finance_v11_i10_coa_gl_bridges as b')
            ->join('finance_v11_company_coas as c','c.id','=','b.v11_coa_id')
            ->join('finance_chart_of_accounts as l','l.id','=','b.legacy_coa_id')
            ->where('b.company_code',$company)->where('c.company_code',$company)
            ->where('b.is_active',true)->where('c.is_active',true)->where('c.is_postable',true)->where('c.is_header',false)
            ->where('l.is_active',true)->where('l.is_postable',true)
            // Align selectable options with prepare(): a mismatched crosswalk must never be offered.
            ->whereColumn('c.code','l.code')
            ->orderBy('c.code')->get(['c.id','c.code','c.name','l.id as legacy_coa_id','l.code as legacy_code']);
        return ['accounts'=>$accounts,'business_date'=>now('Asia/Makassar')->toDateString(),'modules'=>self::MODULES];
    }

    public function prepare(string $company, ?string $outlet, array $v11Lines): array
    {
        $this->assertReady();
        $scope = $this->scopeResolver->resolve($company, $outlet);
        if (count($v11Lines)<2 || count($v11Lines)>100) throw new InvalidArgumentException('Baris jurnal harus 2–100.');
        $items=[]; $debitCents=0; $creditCents=0;
        foreach (array_values($v11Lines) as $i=>$line) {
            if (!is_array($line)) throw new InvalidArgumentException('Format baris tidak valid.');
            $id=trim((string)($line['v11_coa_id']??''));
            $bridge=DB::table('finance_v11_i10_coa_gl_bridges as b')
                ->join('finance_v11_company_coas as v','v.id','=','b.v11_coa_id')
                ->join('finance_chart_of_accounts as l','l.id','=','b.legacy_coa_id')
                ->where('b.company_code',$scope['company_code'])->where('b.v11_coa_id',$id)
                ->where('b.is_active',true)->where('v.company_code',$scope['company_code'])
                ->where('v.is_active',true)->where('v.is_postable',true)->where('v.is_header',false)
                ->where('l.is_active',true)->where('l.is_postable',true)
                ->first(['v.code as v11_code','l.id as legacy_coa_id','l.code as legacy_code']);
            if (!$bridge || (string)$bridge->v11_code !== (string)$bridge->legacy_code) {
                throw new InvalidArgumentException('Baris '.($i+1).': CoA V11 belum memiliki crosswalk GL aktif dengan kode yang sesuai.');
            }
            $d=$this->cents($line['debit']??0);$c=$this->cents($line['credit']??0);
            if (($d>0 && $c>0)||($d===0 && $c===0)) throw new InvalidArgumentException('Baris '.($i+1).': harus tepat salah satu debit/credit.');
            $memo=trim((string)($line['description']??''));
            if (mb_strlen($memo)>2000) throw new InvalidArgumentException('Memo jurnal terlalu panjang.');
            $items[]=['v11_coa_id'=>$id,'legacy_coa_id'=>(string)$bridge->legacy_coa_id,
                'account_id'=>(string)$bridge->legacy_coa_id,'debit'=>$d/100,'credit'=>$c/100,
                'description'=>$memo?:'Baris jurnal '.($i+1),'v11_code'=>(string)$bridge->v11_code];
            $debitCents+=$d;$creditCents+=$c;
        }
        if ($debitCents<=0 || $debitCents!==$creditCents) {
            throw new InvalidArgumentException('Jurnal harus balance tepat hingga sen: debit '.($debitCents/100).', kredit '.($creditCents/100));
        }
        return ['scope'=>$scope,'lines'=>$items,'total_debit'=>$debitCents/100,'total_credit'=>$creditCents/100];
    }

    public function stage(array $data, ?string $actor): array
    {
        $company=strtoupper(trim((string)$data['company_code']));
        $outlet=$data['outlet_id']??null;
        $prepared=$this->prepare($company,$outlet,$data['lines']);
        $module=strtoupper(trim((string)$data['source_module']));
        if (!in_array($module,self::MODULES,true)) throw new InvalidArgumentException('Jenis General Posting tidak valid.');
        $identity=trim((string)$data['source_identity']);
        if ($identity==='' || mb_strlen($identity)>110) throw new InvalidArgumentException('Source identity wajib diisi maksimal 110 karakter.');
        // Deterministic source key; prevents a second economic event for the same PT/module/identity.
        $key='ERP11:'.$company.':'.($outlet ?: 'PT').':'.$module.':'.hash('sha256',$identity);
        $existing=DB::table('finance_general_postings')->where('source_key',$key)->first(['id','status']);
        if ($existing) throw new InvalidArgumentException('Dokumen sumber sudah tercatat ('.(string)$existing->status.'). Edit draft yang ada; jangan buat duplikat.');
        $meta=['v11_i10'=>['source_identity'=>$identity,'category'=>$module,
            'v11_lines'=>array_map(fn($l)=>['v11_coa_id'=>$l['v11_coa_id'],'legacy_coa_id'=>$l['legacy_coa_id']],$prepared['lines'])],
            'posting_category'=>$module,'v11_bridge'=>'I10'];
        $stage=$this->general->stageSystem([
            'source_key'=>$key,'source_code'=>'ERP11_'.$module,'source_module'=>$module,
            'source_identity'=>$identity,'company_code'=>$company,'outlet_id'=>$outlet,
            'business_date'=>$data['business_date'],'journal_date'=>$data['journal_date']??$data['business_date'],
            'marking'=>$data['marking']??'UNMARKING','reference_no'=>$data['reference_no']??null,
            'description'=>$data['description'],'metadata'=>$meta,
        ],array_map(fn($l)=>['account_id'=>$l['account_id'],'debit'=>$l['debit'],'credit'=>$l['credit'],'description'=>$l['description']],$prepared['lines']),$actor,false);
        return $stage+['category'=>$module,'total_debit'=>$prepared['total_debit'],'total_credit'=>$prepared['total_credit']];
    }

    /** Guard before any GL POST for an I10 record (also protects old /general-posting/{id}/post API). */
    public function assertPersisted(object $posting, array $legacyLines): void
    {
        $meta=$this->decode($posting->metadata);
        if (!isset($meta['v11_i10'])) return;
        $declared=(array)($meta['v11_i10']['v11_lines']??[]);
        if (count($declared)!==count($legacyLines)) throw new InvalidArgumentException('I10 mapping snapshot tidak sesuai baris jurnal.');
        $v11=[];
        foreach ($legacyLines as $i=>$line) {
            $record=$declared[$i]??[];
            if ((string)($record['legacy_coa_id']??'') !== (string)($line['account_id']??'')) {
                throw new InvalidArgumentException('CoA GL telah berubah sejak draft dibuat. Koreksi dengan mapping I10 yang disetujui.');
            }
            $v11[]=['v11_coa_id'=>(string)($record['v11_coa_id']??''),'debit'=>$line['debit'],'credit'=>$line['credit'],'description'=>$line['description']??''];
        }
        $this->prepare((string)$posting->company_code,$posting->outlet_id?$posting->outlet_id:null,$v11);
    }

    /** Maps existing GL correction selections back to explicit PT-specific CoA. */
    public function v11LinesFromLegacy(string $company, array $legacyLines): array
    {
        $result=[];
        foreach ($legacyLines as $line) {
            $bridge=DB::table('finance_v11_i10_coa_gl_bridges as b')
                ->join('finance_v11_company_coas as v','v.id','=','b.v11_coa_id')
                ->where('b.company_code',$company)->where('b.legacy_coa_id',$line['account_id'])
                ->where('b.is_active',true)->where('v.company_code',$company)
                ->where('v.is_active',true)->where('v.is_postable',true)->where('v.is_header',false)
                ->first(['v.id']);
            if (!$bridge) throw new InvalidArgumentException('CoA GL pada koreksi belum memiliki mapping V11 untuk PT '.$company);
            $result[]=['v11_coa_id'=>(string)$bridge->id,'debit'=>$line['debit'],'credit'=>$line['credit'],'description'=>$line['description']??''];
        }
        $checked=$this->prepare($company,null,$result); // PT mapping validity also asserted at posting time
        return array_map(fn($line)=>['v11_coa_id'=>$line['v11_coa_id'],'legacy_coa_id'=>$line['legacy_coa_id']],$checked['lines']);
    }

    public function ensureI10(string $id): object
    {
        $row=DB::table('finance_general_postings')->where('id',$id)->first();
        if (!$row || !str_starts_with((string)$row->source_key,'ERP11:') || !isset($this->decode($row->metadata)['v11_i10'])) {
            throw new InvalidArgumentException('Dokumen bukan General Posting ERP V11 I10.');
        }
        return $row;
    }

    public function listing(array $outletIds,bool $corporate,string $company,int $limit=30): array
    {
        $q=DB::table('finance_general_postings as g')->where('g.source_key','like','ERP11:%')
            ->when($company!=='',fn($q)=>$q->where('g.company_code',$company))
            ->where(function($q)use($outletIds,$corporate):void{
                if ($outletIds) $q->whereIn('g.outlet_id',$outletIds);
                if ($corporate) {if ($outletIds)$q->orWhereNull('g.outlet_id');else $q->whereNull('g.outlet_id');}
                elseif (!$outletIds)$q->whereRaw('1=0');
            });
        return $q->orderByDesc('g.created_at')->limit(min(100,max(1,$limit)))
            ->get(['g.id','g.posting_no','g.source_code','g.reference_no','g.status','g.company_code','g.outlet_id','g.marking','g.business_date','g.amount','g.source_fingerprint','g.posting_version'])->map(fn($r)=>(array)$r)->all();
    }

    private function cents(mixed $v): int
    {
        if (!is_numeric($v) || !is_finite((float)$v) || (float)$v<0) throw new InvalidArgumentException('Nilai debit/credit harus angka tidak negatif.');
        $value=(string)$v;
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/',$value)) throw new InvalidArgumentException('Nilai debit/credit maksimal dua desimal.');
        if ((float)$v>99999999999) throw new InvalidArgumentException('Nominal jurnal melewati batas.');
        return (int) round((float)$v*100);
    }
    private function decode(mixed $v):array{$d=is_array($v)?$v:json_decode((string)$v,true);return is_array($d)?$d:[];}
}
