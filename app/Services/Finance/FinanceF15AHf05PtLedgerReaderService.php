<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;

/**
 * Controlled local read migration candidate: F05 PT GL -> F13 statements ->
 * F14B accounting parity and F03-HF04 domain readers. Zero writes, zero
 * legacy journal fallback, no production route replacement.
 */
final class FinanceF15AHf05PtLedgerReaderService
{
    public function __construct(
        private readonly FinanceF05V11LedgerReadService $ledger,
        private readonly FinanceF13WorksheetService $worksheet,
        private readonly FinanceF14BClosingParityService $parity,
        private readonly FinanceF03Hf04PtLedgerConsumerService $domain,
        private readonly FinanceF03Hf02JournalReferenceAdapter $identity,
    ) {}

    public function laneStatus(): array
    {
        $db = DB::connection();
        $environment = (string)app()->environment();
        $database = (string)$db->getDatabaseName();
        $host = strtolower(trim((string)$db->getConfig('host')));
        $local = $environment === 'local' && $database === 'pos_jaya'
            && $db->getDriverName() === 'mysql'
            && in_array($host,['localhost','127.0.0.1','::1'],true);
        $optIn = config('finance_f15a_hf05.pt_reader_enabled',false) === true;
        return [
            'enabled'=>$local && $optIn,
            'opt_in_configured'=>$optIn,
            'environment_is_local'=>$environment==='local',
            'database_is_local_pos_jaya'=>$database==='pos_jaya',
            'mysql_loopback'=>$db->getDriverName()==='mysql' && in_array($host,['localhost','127.0.0.1','::1'],true),
            'read_source'=>'PT_V11_POSTED_ONLY',
            'all_pt_finance_read'=>true,
            'production_reader_switched'=>false,
            'production_writer_armed'=>false,
            'database_writes'=>0,
        ];
    }

    public function ledgerOverview(array $filters): array
    {
        $this->assertLocalReader();
        $company=self::company((string)($filters['company_code']??'ALL'),true);
        if ($company==='ALL') unset($filters['company_code']);
        else $filters['company_code']=$company;
        $overview=$this->ledger->overview($filters);
        $count=$this->postedCount($company,$filters['date_from']??null,$filters['date_to']??null,
            $filters['date_basis']??'BUSINESS');
        $allTimeCount=$this->postedCount($company,null,null,'BUSINESS');
        return ['contract'=>'ERP-FIX-FINANCE-F15-A-HF05','mode'=>'LOCAL_READ_ONLY_PT_LEDGER',
            'status'=>$allTimeCount===0?'NO_POSTED_PT_FIXTURE_NOT_TESTABLE':
                ($count===0?'NO_POSTED_IN_REQUESTED_DATE_RANGE':'PT_LEDGER_CANDIDATE_REVIEW_REQUIRED'),
            'company_code'=>$company,'posted_journal_count'=>$count,'all_time_posted_count'=>$allTimeCount,
            'ledger'=>$overview,'journal_source'=>'PT_V11_POSTED_ONLY','legacy_included'=>false,
            'draft_included'=>false,'accounting_certified'=>false,'consolidated'=>false,
            'database_writes'=>0,'gl_posted'=>false,'production_reader_switched'=>false];
    }

    public function statement(string $kind,array $filters): array
    {
        $this->assertLocalReader();
        if (!in_array($kind,['profit-loss','balance-sheet','cash-flow'],true))
            throw new InvalidArgumentException('Jenis laporan tidak dikenal.');
        $company=self::company((string)($filters['company_code']??''));
        unset($filters['company_code']);
        $report=$this->worksheet->report($kind,['scope'=>'PT:'.$company]+$filters);
        return ['contract'=>'ERP-FIX-FINANCE-F15-A-HF05','mode'=>'LOCAL_READ_ONLY_PT_REPORT',
            'company_code'=>$company,'kind'=>$kind,'report'=>$report,
            'legacy_included'=>false,'accounting_certified'=>false,
            'database_writes'=>0,'production_reader_switched'=>false];
    }

    public function accountingParity(string $company,string $from,string $to): array
    {
        $this->assertLocalReader();
        $company=self::company($company);
        $evidence=$this->parity->report(['company'=>$company,'date_from'=>$from,'date_to'=>$to]);
        return ['contract'=>'ERP-FIX-FINANCE-F15-A-HF05',
            'mode'=>'LOCAL_READ_ONLY_ACCOUNTING_PARITY','company_code'=>$company,
            'status'=>$evidence['status'],'evidence'=>$evidence,
            'certified'=>false,'writer_armed'=>false,'production_reader_switched'=>false,
            'database_writes'=>0];
    }

    public function settlementCandidates(string $company,array $filters=[]): array
    {
        $this->assertLocalReader();
        $company=self::company($company);
        if (!Schema::hasTable('finance_outlet_company_mappings'))
            throw new LogicException('Mapping outlet PT belum tersedia.');
        $ids=DB::table('finance_outlet_company_mappings')->where('company_code',$company)
            ->where('is_active',true)->distinct()->orderBy('outlet_id')->limit(201)
            ->pluck('outlet_id')->map(static fn($id):string=>(string)$id)->all();
        if (count($ids)>200) throw new LogicException('Terlalu banyak outlet untuk kandidat reader; audit scope.');
        $outlet=trim((string)($filters['outlet_id']??''));
        if ($outlet!=='' && !in_array($outlet,$ids,true))
            throw new InvalidArgumentException('Outlet tidak terdaftar pada PT yang dipilih.');
        $rows=$this->domain->settlementSources($company,$ids,$filters);
        return ['contract'=>'ERP-FIX-FINANCE-F15-A-HF05','mode'=>'LOCAL_READ_ONLY_I12_CANDIDATES',
            'status'=>$rows===[]?'NO_POSTED_I11_PT_SOURCE_NOT_TESTABLE':'PT_I12_CANDIDATES_REVIEW_REQUIRED',
            'company_code'=>$company,'source_count'=>count($rows),'items'=>$rows,
            'can_stage_from_this_preview'=>false,'legacy_included'=>false,
            'reader_fallback_to_legacy'=>false,'production_i12_switched'=>false,
            'database_writes'=>0];
    }

    public function revenueForReclass(string $company,string $i11LinkId): array
    {
        $this->assertLocalReader();
        $company=self::company($company);
        $evidence=$this->domain->reclassRevenue($company,$i11LinkId);
        return ['contract'=>'ERP-FIX-FINANCE-F15-A-HF05','mode'=>'LOCAL_READ_ONLY_I17_REVENUE',
            'status'=>'PT_REVENUE_CANDIDATE_REVIEW_REQUIRED','evidence'=>$evidence,
            'can_stage_legacy_reclass'=>false,'production_i17_switched'=>false,
            'database_writes'=>0];
    }

    public function gpJournal(string $company,string $gpId): array
    {
        $this->assertLocalReader();
        $company=self::company($company);
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$gpId))
            throw new InvalidArgumentException('ULID General Posting tidak valid.');
        $identity=$this->identity->inspect($company,strtoupper($gpId));
        if (($identity['issues']??[])!==[])
            throw new LogicException('GP/PT typed identity memiliki temuan: '.implode(', ',$identity['issues']));
        $reference=$identity['current_version_reference']??null;
        if (!$reference || ($reference['ledger_system']??'')!==FinanceF03Hf02JournalReferenceAdapter::PT
            || !($reference['safe_for_pt_fk']??false) || ($reference['journal_status']??'')!=='POSTED') {
            return ['contract'=>'ERP-FIX-FINANCE-F15-A-HF05','mode'=>'LOCAL_READ_ONLY_GP_IDENTITY',
                'status'=>'NO_CURRENT_POSTED_PT_JOURNAL_NOT_TESTABLE',
                'company_code'=>$company,'general_posting_id'=>strtoupper($gpId),
                'journal'=>null,'references'=>$identity['references'],
                'legacy_included'=>false,'database_writes'=>0];
        }
        $journal=$this->ledger->journal((string)$reference['journal_entry_id']);
        if ((string)$journal['company_code']!==$company
            || (string)$journal['source_id']!==strtoupper($gpId))
            throw new LogicException('Jurnal PT tidak cocok dengan identitas GP/PT.');
        $debit=0;$credit=0;
        foreach($journal['lines'] as $line){
            $debit+=PtJournalDraftPlanner::decimalToCents((string)$line->debit);
            $credit+=PtJournalDraftPlanner::decimalToCents((string)$line->credit);
        }
        $balanced=$debit>0 && $debit===$credit
            && $debit===PtJournalDraftPlanner::decimalToCents((string)$journal['total_debit'])
            && $credit===PtJournalDraftPlanner::decimalToCents((string)$journal['total_credit']);
        return ['contract'=>'ERP-FIX-FINANCE-F15-A-HF05','mode'=>'LOCAL_READ_ONLY_GP_IDENTITY',
            'status'=>$balanced?'PT_GP_JOURNAL_ARITHMETIC_PASS_SIGNOFF_PENDING':'PT_GP_JOURNAL_REVIEW_REQUIRED',
            'company_code'=>$company,'general_posting_id'=>strtoupper($gpId),
            'journal'=>$journal,'line_count'=>count($journal['lines']),
            'balanced'=>$balanced,'references'=>$identity['references'],
            'legacy_included'=>false,'database_writes'=>0];
    }

    private function postedCount(string $company,?string $from,?string $to,string $basis): int
    {
        $q=DB::table('finance_pt_journal_entries')->where('status','POSTED');
        if ($company!=='ALL')$q->where('company_code',$company);
        $date=$basis==='JOURNAL'?'journal_date':'business_date';
        if ($from)$q->where($date,'>=',$from);
        if ($to)$q->where($date,'<=',$to);
        return $q->count();
    }

    public static function company(string $raw,bool $allowAll=false): string
    {
        $company=strtoupper(trim($raw));
        if (!in_array($company,$allowAll?['BKJB','MDMF','APB','ALL']:['BKJB','MDMF','APB'],true))
            throw new InvalidArgumentException('Scope PT tidak valid.');
        return $company;
    }

    private function assertLocalReader(): void
    {
        if (!$this->laneStatus()['enabled'])
            throw new LogicException('HF05 reader hanya untuk APP_ENV=local + MySQL loopback pos_jaya dan opt-in eksplisit.');
    }
}
