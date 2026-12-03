<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF03Hf03PtDomainJournalAdapter;
use App\Services\Finance\FinanceF15AHf03PayrollPurchasingLifecycleService;
use App\Services\Finance\FinanceF15ALocalGpWriterService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Read-only local I13/I14 preflight. Does not approve posting or opening periods. */
final class FinanceF15AHf03PayrollPurchasingAuditCommand extends Command
{
    protected $signature = 'finance:f15a-hf03-audit {--company=BKJB} {--posting=} {--json}';
    protected $description = 'Read-only F15-A-HF03 Payroll/Purchasing native PT callback preflight';

    public function handle(): int
    {
        $company = strtoupper(trim((string)$this->option('company')));
        $id = strtoupper(trim((string)$this->option('posting')));
        $lane = app(FinanceF15ALocalGpWriterService::class)->laneStatus();
        $needed = ['finance_general_postings','finance_f03_gp_v11_draft_lines',
            'finance_v11_i13_payroll_accruals','finance_v11_i13_payroll_payments',
            'finance_v11_i14_events','finance_f03_hf03_pt_domain_journal_refs',
            'finance_pt_journal_entries','finance_pt_general_posting_links',
            'finance_v1_i06_period_controls'];
        $missing = array_values(array_filter($needed,static fn(string $table):bool => !Schema::hasTable($table)));
        $findings = [];
        if(!in_array($company,['BKJB','MDMF'],true))$findings[]='PT_NOT_SUPPORTED';
        if(!$lane['enabled'])$findings[]='F15A_LOCAL_WRITER_NOT_ENABLED';
        if(!$lane['payroll_purchasing_domain_enabled'])$findings[]='HF03_I13_I14_OPT_IN_OFF';
        if($missing!==[])$findings[]='REQUIRED_TABLES_MISSING';
        $sample=null;
        $sources=['ERP11_PAYROLL','ERP11_BIAYA'];
        $counts=[];
        if($missing===[]&&in_array($company,['BKJB','MDMF'],true)){
            $gp=DB::table('finance_general_postings')->where('company_code',$company)
                ->whereIn('source_code',$sources)->get(['id','source_code','status','metadata']);
            $counts=['total_gp'=>$gp->count(), 'native_hf03'=>0,'legacy_i10_or_other'=>0,
                'draft'=>0,'posted'=>0];
            foreach($gp as $row){
                $meta=json_decode((string)$row->metadata,true);
                $native=is_array($meta)&&($meta['posting_mode']??'')==='V11_NATIVE_SNAPSHOT'
                    && str_starts_with((string)($meta['source_identity']??''),'ERP_F15A_HF03_');
                $counts[$native?'native_hf03':'legacy_i10_or_other']++;
                if($row->status==='DRAFT')$counts['draft']++;
                if($row->status==='POSTED')$counts['posted']++;
            }
            if($id!==''){
                try{
                    $row=DB::table('finance_general_postings')->where('company_code',$company)->where('id',$id)->first();
                    if(!$row)$findings[]='GP_NOT_IN_COMPANY';
                    else{
                        $domain=app(FinanceF03Hf03PtDomainJournalAdapter::class)->inspect($company,$id);
                        $sample=['gp_id'=>$id,'source_code'=>$row->source_code,'status'=>$row->status,
                            'domain_sources'=>$domain['domain_sources'],'domain_findings'=>$domain['findings']];
                        if($lane['payroll_purchasing_domain_enabled']){
                            try{$sample['callback_plan']=app(FinanceF15AHf03PayrollPurchasingLifecycleService::class)
                                ->preview($row,$domain,$row->status==='POSTED'?'reverse':'post');}
                            catch(Throwable $e){$sample['callback_blocker']=$e->getMessage();$findings[]='CALLBACK_PREFLIGHT_BLOCKED';}
                        }
                    }
                }catch(Throwable $e){$findings[]='SAMPLE_AUDIT_EXCEPTION: '.$e->getMessage();}
            }
        }
        $this->line(json_encode([
            'contract'=>'ERP-FIX-FINANCE-F15-A-HF03','mode'=>'CLI_READ_ONLY',
            'status'=>$findings===[]?'LOCAL_I13_I14_PREFLIGHT_PASS_RUNTIME_UAT_PENDING'
                :'LOCAL_I13_I14_PREFLIGHT_REVIEW_REQUIRED',
            'company_code'=>$company,'supported_modules'=>['I13_PAYROLL_ACCRUAL_PAYMENT','I14_PRV2_FUND_EXPENSE'],
            'excluded'=>['I14_PO_COMMITMENT_NON_LEDGER','I20B_I20C_I20D_NATIVE_PURCHASING','LEGACY_I10_DRAFTS','OTHER_DOMAIN_CALLBACKS'],
            'lane'=>$lane,'missing_tables'=>$missing,'source_counts'=>$counts,'sample_gp'=>$sample,
            'findings'=>$findings,'database_writes'=>0,'legacy_journal_writes'=>0,
            'gl_posted'=>false,'production_writer_armed'=>false,
            'next'=>'Buat draft native I13/I14 baru setelah backup dan flag lokal aktif, period OPEN dengan approval, lalu UAT POST/reversal + Spatie negatif. Tidak ada cutover produksi.',
        ],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
        return self::SUCCESS;
    }
}
