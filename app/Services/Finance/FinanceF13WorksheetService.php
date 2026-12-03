<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Worksheet read model. Only F05 PT V11 POSTED lines; never a legacy fallback. */
final class FinanceF13WorksheetService
{
    private const COMPANIES = ['BKJB', 'MDMF', 'APB'];
    private const PL = [
        'REVENUE' => 'Pendapatan', 'COGS' => 'Beban Pokok Penjualan',
        'EXPENSE' => 'Beban Operasional', 'OTHER_INCOME' => 'Pendapatan Lain-lain',
        'OTHER_EXPENSE' => 'Beban Lain-lain',
    ];
    private const BS = ['ASSET' => 'Aset', 'LIABILITY' => 'Liabilitas', 'EQUITY' => 'Ekuitas'];

    public function __construct(
        private readonly FinanceF05V11LedgerReadService $ledger,
        private readonly FinanceF13BCashFlowService $cashFlow,
    ) {}

    public function options(): array
    {
        $options = $this->ledger->options();
        return ['companies' => $options['companies'], 'outlets' => $options['outlets'],
            'markings' => ['ALL','MARKING','UNMARKING'], 'source' => 'PT_V11_POSTED_ONLY',
            'read_scope' => 'ALL_PT', 'consolidated' => false,
            'notice' => 'ALL PT adalah agregasi administratif, bukan konsolidasi dengan eliminasi antarperusahaan.'];
    }

    public function report(string $kind, array $filters): array
    {
        if (!in_array($kind, ['profit-loss','balance-sheet','cash-flow'], true)) {
            throw new InvalidArgumentException('Jenis laporan tidak tersedia.');
        }
        $scope = $this->scope($filters['scope'] ?? 'ALL');
        $marking = strtoupper((string)($filters['marking'] ?? 'ALL'));
        if (!in_array($marking, ['ALL','MARKING','UNMARKING'], true)) {
            throw new InvalidArgumentException('Marking tidak valid.');
        }
        $basis = strtoupper((string)($filters['date_basis'] ?? 'BUSINESS'));
        if (!in_array($basis, ['BUSINESS','JOURNAL'], true)) {
            throw new InvalidArgumentException('Basis tanggal tidak valid.');
        }
        $common = $scope['filter'] + ['marking'=>$marking];
        if ($kind === 'balance-sheet') {
            $asOf=(string)$filters['as_of']; $compareAsOf=(string)$filters['compare_as_of'];
            $current=$this->balanceAt($common,$asOf);
            $comparative=$this->balanceAt($common,$compareAsOf);
            $parts=$this->merge($current['parts'],$comparative['parts'],self::BS);
            $total=function(array $byType):array {
                $assets=$byType['ASSET']??0; $liab=$byType['LIABILITY']??0;
                $equity=($byType['EQUITY']??0)+($byType['CURRENT_EARNINGS']??0);
                return ['assets'=>$this->cash($assets),'liabilities'=>$this->cash($liab),
                    'equity'=>$this->cash($equity),'current_earnings'=>$this->cash($byType['CURRENT_EARNINGS']??0),
                    'balance_check'=>$this->cash($assets-$liab-$equity),
                    'balanced'=>abs($assets-$liab-$equity)<=1];
            };
            $summary=['current'=>$total($current['totals']),'comparative'=>$total($comparative['totals'])];
            $hasPost=$current['journals']>0 || $comparative['journals']>0;
            $status=$hasPost?'OPENING_AND_CLOSING_REVIEW_REQUIRED':'NO_POSTED_PT_JOURNALS';
            $period=['as_of'=>$asOf,'compare_as_of'=>$compareAsOf,'marking'=>$marking];
        } else {
            $from=(string)$filters['date_from']; $to=(string)$filters['date_to'];
            $compareFrom=(string)$filters['compare_from']; $compareTo=(string)$filters['compare_to'];
            $period=['date_from'=>$from,'date_to'=>$to,'compare_from'=>$compareFrom,
                'compare_to'=>$compareTo,'marking'=>$marking,'date_basis'=>$kind==='cash-flow'?'JOURNAL':$basis];
            if ($kind === 'profit-loss') {
                $current=$this->profitPeriod($common,$from,$to,$basis);
                $comparative=$this->profitPeriod($common,$compareFrom,$compareTo,$basis);
                $parts=$this->merge($current['parts'],$comparative['parts'],self::PL);
                $summary=['current'=>$this->profitSummary($current['totals']),
                    'comparative'=>$this->profitSummary($comparative['totals'])];
                $status=$current['journals']+$comparative['journals']>0?'V11_WORKSHEET_REVIEW_REQUIRED':'NO_POSTED_PT_JOURNALS';
            } else {
                $cash=$this->cashFlow->report($common,['date_from'=>$from,'date_to'=>$to,
                    'compare_from'=>$compareFrom,'compare_to'=>$compareTo]);
                $parts=$cash['sections'];$summary=$cash['summary'];$status=$cash['status'];
            }
        }

        return ['kind'=>$kind,'status'=>$status,'journal_source'=>'PT_V11_POSTED_ONLY',
            'legacy_included'=>false,'draft_included'=>false,'is_certified'=>false,
            'scope'=>['kind'=>$scope['kind'],'label'=>$scope['label'],'consolidated'=>false],
            'filters'=>$period,'sections'=>$parts,'summary'=>$summary,
            'findings'=>$kind==='cash-flow'?($cash['findings']??[]):[],
            'posted_journal_count'=>$kind==='cash-flow'?($cash['posted_journal_count']??0):null,
            'notice'=>$kind==='cash-flow'
                ? $cash['notice']
                : 'Kertas kerja V11 hanya berasal dari jurnal PT POSTED; saldo awal, penutupan tahun dan paritas neraca masih perlu sertifikasi. ALL PT bukan laporan konsolidasian.',
            'database_writes'=>0,'gl_posted'=>false];
    }

    private function scope(string $raw): array
    {
        $raw=trim($raw);
        if ($raw==='' || $raw==='ALL') return ['kind'=>'ALL','label'=>'Semua PT (bukan konsolidasi)','filter'=>[]];
        if (str_starts_with($raw,'PT:')) {
            $company=strtoupper(substr($raw,3));
            if (!in_array($company,self::COMPANIES,true)) throw new InvalidArgumentException('PT tidak valid.');
            return ['kind'=>'PT','label'=>'PT '.$company,'filter'=>['company_code'=>$company]];
        }
        if (str_starts_with($raw,'OUTLET:')) {
            $id=substr($raw,7);
            if (!preg_match('/^[A-Za-z0-9]{26}$/',$id)) throw new InvalidArgumentException('ID outlet tidak valid.');
            $row=DB::table('outlets as o')
                ->join('finance_outlet_company_mappings as m',function($join):void {
                    $join->on('m.outlet_id','=','o.id')->where('m.is_active',true);
                })->where('o.id',$id)->whereIn('m.company_code',self::COMPANIES)
                ->first(['o.id','o.name','m.company_code']);
            if (!$row) throw new InvalidArgumentException('Outlet belum memiliki PT aktif.');
            return ['kind'=>'OUTLET','label'=>(string)$row->name.' · PT '.$row->company_code,
                'filter'=>['company_code'=>(string)$row->company_code,'outlet_id'=>(string)$row->id]];
        }
        throw new InvalidArgumentException('Scope tidak dikenal.');
    }

    /** Separate account/company rows, no intercompany eliminations. */
    private function accounts(array $filters,string $mode): array
    {
        $data=$this->ledger->overview($filters);
        $parts=[]; $totals=[]; $journals=0;
        foreach ($data['groups']??[] as $group) {
            $type=(string)$group['account_type'];
            foreach ($group['accounts']??[] as $code) foreach ($code['companies']??[] as $a) {
                $cents=(int)round((float)($a[$mode]??0)*100);
                if ($cents===0) continue;
                $key=$a['company_code'].'|'.$a['account_id'];
                $parts[$type][$key]=['account_id'=>$key,
                    'company_code'=>(string)$a['company_code'],
                    'account_code'=>(string)$a['account_code'],
                    'account_name'=>(string)$a['account_name'], 'cents'=>$cents];
                $totals[$type]=($totals[$type]??0)+$cents;
                $journals+=(int)($a['journal_count']??0);
            }
        }
        return ['parts'=>$parts,'totals'=>$totals,'journals'=>$journals];
    }

    private function profitPeriod(array $common,string $from,string $to,string $basis): array
    {
        $r=$this->accounts($common+['date_from'=>$from,'date_to'=>$to,'date_basis'=>$basis],'movement');
        $r['parts']=array_intersect_key($r['parts'],self::PL);
        $r['totals']=array_intersect_key($r['totals'],self::PL);
        return $r;
    }

    private function balanceAt(array $common,string $asOf): array
    {
        // Entire posted history, not a guessed opening amount. Year-end
        // retained earnings/reclassification must be certified separately.
        $r=$this->accounts($common+['date_from'=>'1900-01-01','date_to'=>$asOf,'date_basis'=>'JOURNAL'],'movement');
        $r['parts']=array_intersect_key($r['parts'],self::BS);
        $r['totals']=array_intersect_key($r['totals'],self::BS);
        $year=(int)substr($asOf,0,4);
        $earnings=$this->profitPeriod($common,$year.'-01-01',$asOf,'JOURNAL');
        $r['journals']+=$earnings['journals'];
        $net=$this->netProfitCents($earnings['totals']);
        $perCompany=[];
        foreach($earnings['parts'] as $type=>$rows) {
            $direction=in_array($type,['REVENUE','OTHER_INCOME'],true)?1:-1;
            foreach($rows as $row) {
                $company=$row['company_code'];
                $perCompany[$company]=($perCompany[$company]??0)+$direction*$row['cents'];
            }
        }
        foreach($perCompany as $company=>$value) if($value!==0) {
            $key='CURRENT_EARNINGS|'.$company;
            $r['parts']['EQUITY'][$key]=[
                'account_id'=>$key,'company_code'=>$company,
                'account_code'=>'—','account_name'=>'Laba/Rugi Berjalan (virtual, review penutupan tahun)',
                'cents'=>$value];
        }
        $r['totals']['CURRENT_EARNINGS']=$net;
        return $r;
    }

    private function merge(array $now,array $compare,array $types): array
    {
        $sections=[];
        foreach($types as $type=>$label) {
            $items=[]; $current=0; $prior=0;
            foreach(array_unique(array_merge(array_keys($now[$type]??[]),array_keys($compare[$type]??[]))) as $key) {
                $a=$now[$type][$key]??$compare[$type][$key];
                $cur=(int)($now[$type][$key]['cents']??0);
                $cmp=(int)($compare[$type][$key]['cents']??0);
                $current+=$cur; $prior+=$cmp;
                $items[]=['account_id'=>$a['account_id'],'company_code'=>$a['company_code'],
                    'account_code'=>$a['account_code'],'account_name'=>$a['account_name'],
                    'current'=>$this->cash($cur),'comparative'=>$this->cash($cmp),
                    'variance'=>$this->cash($cur-$cmp)];
            }
            usort($items,fn($a,$b)=>strcmp($a['company_code'].'|'.$a['account_code'],$b['company_code'].'|'.$b['account_code']));
            $sections[]=['code'=>$type,'label'=>$label,'items'=>$items,
                'current'=>$this->cash($current),'comparative'=>$this->cash($prior),
                'variance'=>$this->cash($current-$prior)];
        }
        return $sections;
    }

    private function netProfitCents(array $t): int
    {
        return ($t['REVENUE']??0)+($t['OTHER_INCOME']??0)
            -($t['COGS']??0)-($t['EXPENSE']??0)-($t['OTHER_EXPENSE']??0);
    }

    private function profitSummary(array $t): array
    {
        $revenue=$t['REVENUE']??0; $cogs=$t['COGS']??0; $operating=$t['EXPENSE']??0;
        return ['revenue'=>$this->cash($revenue),'cogs'=>$this->cash($cogs),
            'gross_profit'=>$this->cash($revenue-$cogs),
            'operating_profit'=>$this->cash($revenue-$cogs-$operating),
            'net_profit'=>$this->cash($this->netProfitCents($t))];
    }

    private function cash(int $cents): string
    {
        return number_format($cents/100,2,'.','');
    }
}
