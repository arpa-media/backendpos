<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF15AHf05PtLedgerReaderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Read-only. No fixtures are created; absence of POSTED is NOT_TESTABLE. */
final class FinanceF15AHf05PtReaderAuditCommand extends Command
{
    protected $signature='finance:f15a-hf05-audit {--company=BKJB} {--from=2026-01-01} {--to=2026-11-30} {--posting=} {--json}';
    protected $description='Read-only F15-A-HF05 PT ledger and accounting reader compatibility preflight';

    public function handle(): int
    {
        $company=strtoupper(trim((string)$this->option('company')));
        $from=(string)$this->option('from');$to=(string)$this->option('to');
        $gpId=strtoupper(trim((string)$this->option('posting')));
        $reader=app(FinanceF15AHf05PtLedgerReaderService::class);
        $lane=$reader->laneStatus();$findings=[];
        try { FinanceF15AHf05PtLedgerReaderService::company($company); }
        catch (Throwable $e) { $findings[]='INVALID_COMPANY'; }
        if (!$lane['enabled'])$findings[]='HF05_PT_READER_OPT_IN_OFF_OR_NONLOCAL';
        $needed=['finance_pt_journal_entries','finance_pt_journal_lines','finance_pt_general_posting_links',
            'finance_v11_company_coas','finance_general_postings','finance_f03_gp_v11_draft_lines',
            'finance_f03_hf03_pt_domain_journal_refs','finance_v11_i11_sales_recon_links',
            'finance_reconciliation_payment_allocations','finance_v1_i06_period_controls'];
        $missing=array_values(array_filter($needed,static fn($table):bool=>!Schema::hasTable($table)));
        if($missing!==[])$findings[]='REQUIRED_TABLES_MISSING';
        $posted=0;$reversed=0;$legacy=0;$sample=null;$parity=null;
        if($missing===[] && in_array($company,['BKJB','MDMF','APB'],true)){
            $posted=DB::table('finance_pt_journal_entries')->where('company_code',$company)->where('status','POSTED')->count();
            $reversed=DB::table('finance_pt_journal_entries')->where('company_code',$company)
                ->whereNotNull('reversal_of_journal_id')->where('status','POSTED')->count();
            $legacy=DB::table('finance_journal_entries')->where('company_code',$company)->where('status','POSTED')->count();
            if($lane['enabled']){
                try{$parity=$reader->accountingParity($company,$from,$to);}
                catch(Throwable $e){$findings[]='ACCOUNTING_PARITY_ERROR: '.$e->getMessage();}
                if($gpId!==''){
                    try{$sample=$reader->gpJournal($company,$gpId);}
                    catch(Throwable $e){$findings[]='SAMPLE_GP_ERROR: '.$e->getMessage();}
                }
            }
        }
        $readerSources=[
            'I12_LEGACY'=>'app/Services/ErpV11/I12SettlementService.php',
            'I17_LEGACY'=>'app/Services/ErpV11/I17HppCategoryPostingService.php',
            'GP_LEGACY'=>'app/Services/Finance/FinanceGeneralPostingService.php',
            'GL_LEGACY'=>'app/Services/Finance/FinanceGeneralLedgerService.php',
            'STATEMENTS_LEGACY'=>'app/Services/Finance/FinanceFinancialStatementService.php',
            'F05_PT'=>'app/Services/Finance/FinanceF05V11LedgerReadService.php',
            'F13_PT'=>'app/Services/Finance/FinanceF13WorksheetService.php',
        ];
        $inventory=[];
        foreach($readerSources as $module=>$relative){
            $code=is_file(base_path($relative))?file_get_contents(base_path($relative)):false;
            $inventory[]=['module'=>$module,'source_present'=>$code!==false,
                'reads_legacy_header'=>$code!==false&&str_contains($code,'finance_journal_entries'),
                'reads_legacy_lines'=>$code!==false&&str_contains($code,'finance_journal_entry_lines'),
                'reads_pt_header'=>$code!==false&&str_contains($code,'finance_pt_journal_entries'),
                'reads_pt_lines'=>$code!==false&&str_contains($code,'finance_pt_journal_lines')];
        }
        $status=$posted===0?'NO_POSTED_PT_FIXTURE_NOT_TESTABLE'
            :($findings===[]?'LOCAL_PT_READER_PARITY_REVIEW_SIGNOFF_PENDING':'LOCAL_PT_READER_REVIEW_REQUIRED');
        if($findings!==[])$status='LOCAL_PT_READER_PREFLIGHT_REVIEW_REQUIRED';
        $this->line(json_encode([
            'contract'=>'ERP-FIX-FINANCE-F15-A-HF05','mode'=>'CLI_READ_ONLY_NO_FIXTURE_REQUIRED',
            'status'=>$status,'company_code'=>$company,'date_from'=>$from,'date_to'=>$to,
            'lane'=>$lane,'missing_tables'=>$missing,
            'pt_posted_journal_count'=>$posted,'pt_reversal_journal_count'=>$reversed,
            'legacy_posted_history_count'=>$legacy,'legacy_included_in_pt_reader'=>false,
            'sample_gp'=>$sample,'accounting_parity'=>$parity,
            'source_reader_inventory'=>$inventory,
            'read_api_ready_for_local_opt_in'=>true,'i12_i17_pt_candidate_only'=>true,
            'legacy_read_endpoints_switched'=>false,'production_reader_switched'=>false,
            'historical_opening_signoff_verified'=>false,'http_spatie_negative_verified'=>false,
            'accounting_certified'=>false,'findings'=>$findings,
            'database_writes'=>0,'gl_posted'=>false,
            'next'=>'Jalankan php -l, route:list, npm run build, read-only HTTP Spatie dan parity per PT dengan POSTED PT asli. Produksi tetap NO-GO.',
        ],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
        return self::SUCCESS;
    }
}
