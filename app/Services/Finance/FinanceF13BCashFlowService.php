<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;

/** PT cash-movement workpaper; source = POSTED PT journal lines only. */
final class FinanceF13BCashFlowService
{
    private const LABELS = [
        'OPERATING'=>'Arus Kas Aktivitas Operasi',
        'INVESTING'=>'Arus Kas Aktivitas Investasi',
        'FINANCING'=>'Arus Kas Aktivitas Pendanaan',
    ];

    public function __construct(private readonly FinanceF13BCashRuleService $rules) {}

    public function report(array $scope,array $dates): array
    {
        $this->rules->assertReady();
        $max=max($dates['date_to'],$dates['compare_to']);
        $q=DB::table('finance_pt_journal_lines as l')
            ->join('finance_pt_journal_entries as j',function($join):void {
                $join->on('j.company_code','=','l.company_code')->on('j.id','=','l.journal_entry_id');
            })->join('finance_v11_company_coas as c',function($join):void {
                $join->on('c.company_code','=','l.company_code')->on('c.id','=','l.company_coa_id');
            })->leftJoin('finance_f13_cash_flow_rules as r',function($join):void {
                $join->on('r.company_code','=','l.company_code')->on('r.company_coa_id','=','l.company_coa_id');
            })->where('j.status','POSTED')->where('j.journal_date','<=',$max);
        if(!empty($scope['company_code'])) $q->where('j.company_code',$scope['company_code']);
        if(!empty($scope['outlet_id'])) $q->where('j.outlet_id',$scope['outlet_id']);
        if(!empty($scope['marking']) && $scope['marking']!=='ALL') $q->where('j.marking',$scope['marking']);
        $rows=$q->orderBy('j.company_code')->orderBy('j.journal_date')->orderBy('j.id')->orderBy('l.line_no')
            ->cursor(['j.id as journal_id','j.company_code','j.journal_date','j.journal_no','l.company_coa_id',
                'c.code as account_code','c.name as account_name','l.debit','l.credit',
                'r.id as rule_id','r.is_cash_account','r.cash_flow_section']);
        $journals=[]; $missing=[]; $imbalanced=[];
        foreach($rows as $r) {
            $key=$r->company_code.'|'.$r->journal_id;
            $journals[$key]??=['date'=>(string)$r->journal_date,'company'=>(string)$r->company_code,
                'number'=>(string)$r->journal_no,'cash'=>0,'debit'=>0,'credit'=>0,'counterparts'=>[],
                'has_unmapped'=>false];
            $cents=static::cents($r->debit)-static::cents($r->credit);
            $journals[$key]['debit']+=static::cents($r->debit);
            $journals[$key]['credit']+=static::cents($r->credit);
            if($r->rule_id===null) {
                $journals[$key]['has_unmapped']=true;
                $missing[$r->company_code.'|'.$r->company_coa_id]=$r->company_code.' · '.$r->account_code.' · '.$r->account_name;
            } elseif((bool)$r->is_cash_account) {
                $journals[$key]['cash']+=$cents;
            } else {
                $journals[$key]['counterparts'][]=['section'=>(string)($r->cash_flow_section??''),
                    'id'=>(string)$r->company_coa_id,'code'=>(string)$r->account_code,
                    'name'=>(string)$r->account_name,'cents'=>$cents];
            }
        }
        if(!$journals) return ['status'=>'NO_POSTED_PT_JOURNALS','sections'=>[],
            'summary'=>['current'=>null,'comparative'=>null],
            'notice'=>'Belum ada jurnal PT V11 POSTED. Cash Flow tidak membuat angka dari transaksi DRAFT atau sumber legacy.',
            'findings'=>[],'posted_journal_count'=>0];
        $companies=array_values(array_unique(array_column($journals,'company')));
        $cashCounts=DB::table('finance_f13_cash_flow_rules')->whereIn('company_code',$companies)
            ->where('is_cash_account',true)->groupBy('company_code')
            ->selectRaw('company_code, COUNT(*) as total')->pluck('total','company_code');
        foreach($companies as $company) if((int)($cashCounts[$company]??0)===0) {
            $missing['CASH_ACCOUNT|'.$company]=$company.' · belum ada akun Kas/Bank eksplisit';
        }
        foreach($journals as $j) if(abs($j['debit']-$j['credit'])>1) {
            $imbalanced[]=$j['number'].' ('.$j['company'].')';
        }
        if($missing || $imbalanced) return ['status'=>$imbalanced?'CASH_FLOW_JOURNAL_IMBALANCE':'CASH_FLOW_V11_MAPPING_REQUIRED',
            'sections'=>[],'summary'=>['current'=>null,'comparative'=>null],
            'notice'=>'Cash Flow ditahan sampai semua akun di jurnal PT POSTED diklasifikasi dan setiap jurnal seimbang. Tidak ada nilai hasil tebakan.',
            'findings'=>array_slice(array_merge(array_map(fn($a)=>'Mapping belum ada: '.$a,array_values($missing)),
                array_map(fn($a)=>'Jurnal tidak seimbang: '.$a,$imbalanced)),0,30),
            'missing_mapping_count'=>count($missing),'imbalanced_count'=>count($imbalanced),
            'posted_journal_count'=>count($journals)];
        $windows=[
            'current'=>[$dates['date_from'],$dates['date_to']],
            'comparative'=>[$dates['compare_from'],$dates['compare_to']],
        ];
        $summary=[]; $groups=[]; $findings=[];
        foreach($windows as $which=>[$start,$end]) {
            $opening=0;$cashMovement=0;$flows=array_fill_keys(array_keys(self::LABELS),0);$unmapped=0;
            foreach($journals as $j) {
                if($j['date']<$start) { $opening+=$j['cash']; continue; }
                if($j['date']>$end) continue;
                $cashMovement+=$j['cash'];
                if($j['cash']===0) continue; // Cash-to-cash transfers have zero total and are not operating flows.
                $sections=array_values(array_unique(array_column($j['counterparts'],'section')));
                if(count($sections)!==1 || !isset(self::LABELS[$sections[0]])) {
                    $unmapped+=$j['cash'];
                    if(count($findings)<30) $findings[]='Klasifikasi jurnal campuran/belum jelas: '.$j['number'].' ('.$j['company'].')';
                    continue;
                }
                $section=$sections[0];$flows[$section]+=$j['cash'];
                $counterparts=array_values(array_unique(array_column($j['counterparts'],'id')));
                $multi=count($counterparts)!==1;
                $first=$j['counterparts'][0];
                $code=$multi?'GABUNGAN':$first['code'];
                $account=$multi?'Transaksi dengan beberapa akun lawan':$first['name'];
                $id=$j['company'].'|'.$section.'|'.($multi?'MULTI':$first['id']);
                $groups[$section][$id]??=['account_id'=>$id,'company_code'=>$j['company'],
                    'account_code'=>$code,'account_name'=>$account,'current'=>0,'comparative'=>0];
                $groups[$section][$id][$which]+=$j['cash'];
            }
            $net=array_sum($flows);$endCash=$opening+$cashMovement;$check=$endCash-$opening-$net;
            $summary[$which]=['opening_cash'=>self::amount($opening),
                'operating'=>self::amount($flows['OPERATING']), 'investing'=>self::amount($flows['INVESTING']),
                'financing'=>self::amount($flows['FINANCING']), 'net_cash_flow'=>self::amount($net),
                'ending_cash'=>self::amount($endCash),'reconciliation_check'=>self::amount($check),
                'unmapped'=>self::amount($unmapped),'reconciled'=>$check===0 && $unmapped===0];
        }
        $sections=[];
        foreach(self::LABELS as $section=>$label) {
            $items=[];$cur=0;$comp=0;
            foreach($groups[$section]??[] as $a) {
                $cur+=$a['current'];$comp+=$a['comparative'];
                $items[]=['account_id'=>$a['account_id'],'company_code'=>$a['company_code'],
                    'account_code'=>$a['account_code'],'account_name'=>$a['account_name'],
                    'current'=>self::amount($a['current']),'comparative'=>self::amount($a['comparative']),
                    'variance'=>self::amount($a['current']-$a['comparative'])];
            }
            usort($items,fn($a,$b)=>strcmp($a['company_code'].'|'.$a['account_code'],$b['company_code'].'|'.$b['account_code']));
            $sections[]=['code'=>$section,'label'=>$label,'items'=>$items,'current'=>self::amount($cur),
                'comparative'=>self::amount($comp),'variance'=>self::amount($cur-$comp)];
        }
        $review=!$summary['current']['reconciled'] || !$summary['comparative']['reconciled'] || $findings;
        return ['status'=>$review?'CASH_FLOW_UNRESOLVED_REVIEW':'V11_CASH_FLOW_WORKSHEET_REVIEW_REQUIRED',
            'sections'=>$sections,'summary'=>$summary,'findings'=>$findings,
            'posted_journal_count'=>count($journals),
            'notice'=>'Arus kas bersih per jurnal PT V11 POSTED; klasifikasi mengikuti akun lawan yang eksplisit. Saldo awal dari riwayat PT tersedia belum ditandatangani; transfer antar-kas dieliminasi secara neto. Bukan pengganti rincian penerimaan/pengeluaran bruto tersertifikasi.'];
    }

    private static function cents(mixed $value): int { return (int)round((float)$value*100); }
    private static function amount(int $cents): string { return number_format($cents/100,2,'.',''); }
}
