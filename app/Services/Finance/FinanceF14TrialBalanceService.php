<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/** Posted-only PT trial balance, no legacy fallback and no journal writes. */
final class FinanceF14TrialBalanceService
{
    private const COMPANIES = ['BKJB','MDMF','APB'];
    private const TABLES = ['finance_pt_journal_entries','finance_pt_journal_lines','finance_v11_company_coas'];

    public function report(array $input): array
    {
        foreach(self::TABLES as $table) if(!Schema::hasTable($table)) {
            throw new RuntimeException('Tabel sumber neraca saldo V11 tidak ada: '.$table);
        }
        $from=(string)$input['date_from'];$to=(string)$input['date_to'];
        if($from>$to) throw new InvalidArgumentException('Tanggal awal melewati tanggal akhir.');
        $scope=$this->scope((string)($input['scope']??'ALL'));
        $marking=strtoupper((string)($input['marking']??'ALL'));
        if(!in_array($marking,['ALL','MARKING','UNMARKING'],true)) {
            throw new InvalidArgumentException('Marking tidak valid.');
        }
        $base=function()use($scope,$marking,$to) {
            $q=DB::table('finance_pt_journal_entries as j')->where('j.status','POSTED')
                ->where('j.journal_date','<=',$to);
            if(isset($scope['company_code'])) $q->where('j.company_code',$scope['company_code']);
            if(isset($scope['outlet_id'])) $q->where('j.outlet_id',$scope['outlet_id']);
            if($marking!=='ALL') $q->where('j.marking',$marking);
            return $q;
        };
        $totalPosted=(clone $base())->count();
        $periodPosted=(clone $base())->where('j.journal_date','>=',$from)->count();
        if($totalPosted===0) return [
            'status'=>'NO_POSTED_PT_JOURNALS','journal_source'=>'PT_V11_POSTED_ONLY',
            'scope'=>$scope['label'],'filters'=>['date_from'=>$from,'date_to'=>$to,'marking'=>$marking],
            'rows'=>[],'totals'=>null,'by_company'=>[], 'posted_journals'=>0,
            'period_posted_journals'=>0,'journal_findings'=>[],
            'period_evidence'=>$this->periods($scope,substr($to,0,7)),
            'is_certified'=>false,'legacy_included'=>false,'draft_included'=>false,
            'notice'=>'Belum ada jurnal PT V11 POSTED pada scope/tanggal tersebut. Saldo tidak dibuat dari GP DRAFT atau legacy.',
            'database_writes'=>0,'gl_posted'=>false,
        ];

        $results=$base()->join('finance_pt_journal_lines as l',function($join):void {
            $join->on('l.company_code','=','j.company_code')->on('l.journal_entry_id','=','j.id');
        })->join('finance_v11_company_coas as c',function($join):void {
            $join->on('c.company_code','=','l.company_code')->on('c.id','=','l.company_coa_id');
        })->select(['l.company_code','l.company_coa_id as account_id','c.code','c.name','c.account_type'])
            ->selectRaw('SUM(CASE WHEN j.journal_date < ? THEN l.debit ELSE 0 END) as opening_debit, SUM(CASE WHEN j.journal_date < ? THEN l.credit ELSE 0 END) as opening_credit',[$from,$from])
            ->selectRaw('SUM(CASE WHEN j.journal_date >= ? THEN l.debit ELSE 0 END) as period_debit, SUM(CASE WHEN j.journal_date >= ? THEN l.credit ELSE 0 END) as period_credit',[$from,$from])
            ->groupBy('l.company_code','l.company_coa_id','c.code','c.name','c.account_type')
            ->orderBy('l.company_code')->orderBy('c.code')->get();
        $rows=[];$totals=$this->emptyTotals();$companies=[];
        foreach($results as $a) {
            $od=self::cents($a->opening_debit);$oc=self::cents($a->opening_credit);
            $pd=self::cents($a->period_debit);$pc=self::cents($a->period_credit);
            $opening=$od-$oc;$closing=$opening+$pd-$pc;
            $values=['opening_debit'=>max($opening,0),'opening_credit'=>max(-$opening,0),
                'period_debit'=>$pd,'period_credit'=>$pc,
                'closing_debit'=>max($closing,0),'closing_credit'=>max(-$closing,0)];
            $companies[$a->company_code]??=$this->emptyTotals();
            foreach($values as $key=>$val) {
                $totals[$key]+=$val;$companies[$a->company_code][$key]+=$val;
            }
            $rows[]=['account_id'=>(string)$a->account_id,'company_code'=>(string)$a->company_code,
                'account_code'=>(string)$a->code,'account_name'=>(string)$a->name,
                'account_type'=>(string)$a->account_type,
                ...array_map(self::amount(...),$values)];
        }
        $companyRows=[];$balanced=true;
        foreach($companies as $code=>$sums) {
            $checks=$this->checks($sums);
            if(in_array(false,$checks,true)) $balanced=false;
            $companyRows[]=['company_code'=>$code,'totals'=>$this->format($sums),'checks'=>$checks];
        }
        $issueQuery=$base()->leftJoin('finance_pt_journal_lines as l',function($join):void {
            $join->on('l.company_code','=','j.company_code')->on('l.journal_entry_id','=','j.id');
        })->select(['j.id','j.company_code','j.journal_no'])
            ->selectRaw('COUNT(l.id) as line_count, MAX(j.total_debit) as header_debit, MAX(j.total_credit) as header_credit, COALESCE(SUM(l.debit),0) as line_debit, COALESCE(SUM(l.credit),0) as line_credit')
            ->groupBy('j.id','j.company_code','j.journal_no')
            ->havingRaw('COUNT(l.id) < 2 OR ABS(COALESCE(SUM(l.debit),0)-COALESCE(SUM(l.credit),0)) > 0.005 OR ABS(COALESCE(SUM(l.debit),0)-MAX(j.total_debit)) > 0.005 OR ABS(COALESCE(SUM(l.credit),0)-MAX(j.total_credit)) > 0.005')
            ->limit(25)->get();
        $issues=[];
        foreach($issueQuery as $j) {
            $issues[]=['journal_id'=>(string)$j->id,'journal_no'=>(string)$j->journal_no,
                'company_code'=>(string)$j->company_code,'line_count'=>(int)$j->line_count,
                'header_debit'=>(string)$j->header_debit,'header_credit'=>(string)$j->header_credit,
                'line_debit'=>(string)$j->line_debit,'line_credit'=>(string)$j->line_credit];
        }
        $status=(!$balanced||$issues)?'TRIAL_BALANCE_REVIEW_REQUIRED':'TRIAL_BALANCE_ARITHMETIC_PASS_UNCERTIFIED';
        return ['status'=>$status,'journal_source'=>'PT_V11_POSTED_ONLY',
            'scope'=>$scope['label'],'filters'=>['date_from'=>$from,'date_to'=>$to,'marking'=>$marking],
            'rows'=>$rows,'totals'=>$this->format($totals),'checks'=>$this->checks($totals),
            'by_company'=>$companyRows,'posted_journals'=>$totalPosted,'period_posted_journals'=>$periodPosted,
            'journal_findings'=>$issues,'journal_findings_limited_to'=>25,
            'period_evidence'=>$this->periods($scope,substr($to,0,7)),
            'is_certified'=>false,'legacy_included'=>false,'draft_included'=>false,
            'notice'=>'Saldo awal berasal dari seluruh histori jurnal V11 POSTED yang tersedia sebelum periode. Keseimbangan aritmetis bukan pengesahan saldo awal, penutupan tahun atau persetujuan Finance Controller.',
            'database_writes'=>0,'gl_posted'=>false];
    }

    private function scope(string $raw): array
    {
        $raw=trim($raw);
        if($raw===''||$raw==='ALL') return ['label'=>'Semua PT (agregasi administratif; bukan konsolidasi)'];
        if(str_starts_with($raw,'PT:')) {
            $code=strtoupper(substr($raw,3));
            if(!in_array($code,self::COMPANIES,true)) throw new InvalidArgumentException('PT tidak valid.');
            return ['label'=>'PT '.$code,'company_code'=>$code];
        }
        if(str_starts_with($raw,'OUTLET:')) {
            $id=substr($raw,7);
            if(!preg_match('/^[A-Za-z0-9]{26}$/D',$id)) throw new InvalidArgumentException('Outlet tidak valid.');
            $row=DB::table('outlets as o')->join('finance_outlet_company_mappings as m',function($join):void {
                $join->on('m.outlet_id','=','o.id')->where('m.is_active',true);
            })->where('o.id',$id)->whereIn('m.company_code',self::COMPANIES)
                ->first(['o.name','m.company_code']);
            if(!$row) throw new InvalidArgumentException('Outlet belum memiliki PT aktif.');
            return ['label'=>(string)$row->name.' · PT '.$row->company_code,
                'company_code'=>(string)$row->company_code,'outlet_id'=>$id];
        }
        throw new InvalidArgumentException('Scope tidak dikenal.');
    }

    private function periods(array $scope,string $ym): array
    {
        if(!Schema::hasTable('finance_v1_i06_period_controls')) {
            return ['status'=>'PERIOD_TABLE_MISSING','period_ym'=>$ym,'companies'=>[]];
        }
        $codes=isset($scope['company_code'])?[$scope['company_code']]:self::COMPANIES;
        $rows=DB::table('finance_v1_i06_period_controls')->where('period_ym',$ym)
            ->whereIn('company_code',$codes)->get(['company_code','is_locked','approval_reference']);
        $indexed=[];
        foreach($rows as $r) $indexed[$r->company_code]=[
            'company_code'=>(string)$r->company_code,'evidence_present'=>true,
            'is_locked'=>(bool)$r->is_locked,'approval_reference_present'=>trim((string)$r->approval_reference)!==''];
        foreach($codes as $code) $indexed[$code]??=['company_code'=>$code,
            'evidence_present'=>false,'is_locked'=>null,'approval_reference_present'=>false];
        return ['status'=>count($rows)===count($codes)?'PERIOD_RECORDS_FOUND_REVIEW_REQUIRED':'PERIOD_EVIDENCE_MISSING',
            'period_ym'=>$ym,'companies'=>array_values($indexed)];
    }

    private function emptyTotals(): array
    {
        return array_fill_keys(['opening_debit','opening_credit','period_debit',
            'period_credit','closing_debit','closing_credit'],0);
    }

    private function checks(array $values): array
    {
        return ['opening_balanced'=>$values['opening_debit']===$values['opening_credit'],
            'period_balanced'=>$values['period_debit']===$values['period_credit'],
            'closing_balanced'=>$values['closing_debit']===$values['closing_credit']];
    }

    private function format(array $values): array { return array_map(self::amount(...),$values); }
    private static function cents(mixed $amount): int { return (int)round((float)$amount*100); }
    private static function amount(int $cents): string { return number_format($cents/100,2,'.',''); }
}
