<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF03Hf03PtDomainJournalAdapter;
use App\Services\Finance\FinanceF03Hf02JournalReferenceAdapter;
use App\Services\Finance\FinanceF15AHf04StockHppLifecycleService;
use App\Services\Finance\FinanceF15ALocalGpWriterService;
use App\Services\Finance\PtJournalDraftPlanner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Read-only inventory; never accepts --apply or approves production cutover. */
final class FinanceF15AHf04StockHppReadersAuditCommand extends Command
{
    protected $signature = 'finance:f15a-hf04-audit {--company=BKJB} {--posting=} {--json}';
    protected $description = 'Read-only local I15–I17 callback and GP/GL/report reader compatibility preflight';

    public function handle(): int
    {
        $company = strtoupper(trim((string)$this->option('company')));
        $gpId = strtoupper(trim((string)$this->option('posting')));
        $lane = app(FinanceF15ALocalGpWriterService::class)->laneStatus();
        $required = ['finance_general_postings','finance_f03_gp_v11_draft_lines',
            'finance_v11_i15_events','finance_v11_i16_events','finance_v11_i17_events',
            'finance_f03_hf03_pt_domain_journal_refs','finance_pt_journal_entries',
            'finance_pt_journal_lines','finance_pt_general_posting_links',
            'finance_v1_i06_period_controls'];
        $missing = array_values(array_filter($required,static fn(string $t):bool=>!Schema::hasTable($t)));
        $findings = [];
        if (!in_array($company,['BKJB','MDMF'],true)) $findings[]='PT_NOT_SUPPORTED';
        if (!$lane['enabled']) $findings[]='F15A_LOCAL_WRITER_OFF';
        if (!$lane['stock_hpp_domain_enabled']) $findings[]='HF04_I16_I17_OPT_IN_OFF';
        if ($missing!==[]) $findings[]='REQUIRED_TABLES_MISSING';
        $counts=[]; $sample=null; $posted=[];
        if ($missing===[] && in_array($company,['BKJB','MDMF'],true)) {
            foreach (['I15'=>'finance_v11_i15_events','I16'=>'finance_v11_i16_events',
                'I17'=>'finance_v11_i17_events'] as $module=>$table) {
                $counts[$module]=DB::table($table)->where('company_code',$company)
                    ->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')->pluck('total','status')->all();
            }
            $posted = ['pt_posted_journals'=>DB::table('finance_pt_journal_entries')
                ->where('company_code',$company)->where('status','POSTED')->count(),
                'pt_posted_line_rows'=>DB::table('finance_pt_journal_lines as l')
                    ->join('finance_pt_journal_entries as j',function($join){
                        $join->on('j.id','=','l.journal_entry_id')->on('j.company_code','=','l.company_code');
                    })->where('j.company_code',$company)->where('j.status','POSTED')->count(),
                'active_pt_i16_i17_sidecars'=>DB::table('finance_f03_hf03_pt_domain_journal_refs')
                    ->where('company_code',$company)->whereIn('module',['I16','I17'])
                    ->where('status','POSTED')->count()];
            if ($gpId!=='') {
                try {
                    $gp=DB::table('finance_general_postings')->where('company_code',$company)->where('id',$gpId)->first();
                    if (!$gp) $findings[]='SAMPLE_GP_NOT_IN_COMPANY';
                    else {
                        $domain=app(FinanceF03Hf03PtDomainJournalAdapter::class)->inspect($company,$gpId);
                        $sample=['gp_id'=>$gpId,'source_code'=>$gp->source_code,'status'=>$gp->status,
                            'domain_sources'=>$domain['domain_sources'],'findings'=>$domain['findings']];
                        $reference=$domain['gp_journal_identity']['current_version_reference'] ?? null;
                        if ($gp->status==='POSTED' && is_array($reference)
                            && ($reference['ledger_system']??'')===FinanceF03Hf02JournalReferenceAdapter::PT
                            && ($reference['safe_for_pt_fk']??false)) {
                            $journal=DB::table('finance_pt_journal_entries')
                                ->where('company_code',$company)->where('id',$reference['journal_entry_id'])
                                ->where('status','POSTED')->first(['id','total_debit','total_credit']);
                            $lines=$journal?DB::table('finance_pt_journal_lines')
                                ->where('company_code',$company)->where('journal_entry_id',$journal->id)
                                ->orderBy('line_no')->limit(101)->get(['debit','credit']):collect();
                            $debit=0;$credit=0;
                            foreach ($lines as $line) {
                                $debit+=PtJournalDraftPlanner::decimalToCents((string)$line->debit);
                                $credit+=PtJournalDraftPlanner::decimalToCents((string)$line->credit);
                            }
                            $sample['pt_shadow_reader_arithmetic']=['journal_id'=>$journal?->id,
                                'line_count'=>$lines->count(),'balanced'=>$journal!==null
                                    && $lines->count()>=2 && $lines->count()<=100
                                    && $debit===$credit && $debit>0
                                    && $debit===PtJournalDraftPlanner::decimalToCents((string)$journal->total_debit)
                                    && $credit===PtJournalDraftPlanner::decimalToCents((string)$journal->total_credit),
                                'production_gl_replaced'=>false];
                        }
                        if ($lane['stock_hpp_domain_enabled'] && in_array((string)$gp->source_code,
                            ['ERP11_OUTLET_SHOP','ERP11_HPP'],true)) {
                            try {
                                $sample['callback_plan']=app(FinanceF15AHf04StockHppLifecycleService::class)
                                    ->preview($gp,$domain,$gp->status==='POSTED'?'reverse':'post');
                            } catch (Throwable $error) {
                                $sample['callback_blocker']=$error->getMessage();
                                $findings[]='CALLBACK_SAMPLE_REQUIRES_REVIEW';
                            }
                        }
                    }
                } catch (Throwable $error) {
                    $findings[]='SAMPLE_PREFLIGHT_EXCEPTION: '.$error->getMessage();
                }
            }
        }
        $consumerFiles = [
            'I12_SETTLEMENT'=>'app/Services/ErpV11/I12SettlementService.php',
            'I17_HPP'=>'app/Services/ErpV11/I17HppCategoryPostingService.php',
            'GP'=>'app/Services/Finance/FinanceGeneralPostingService.php',
            'GL'=>'app/Services/Finance/FinanceGeneralLedgerService.php',
            'REPORT'=>'app/Services/Finance/FinanceFinancialStatementService.php',
        ];
        $readers=[];
        foreach ($consumerFiles as $module=>$relative) {
            $path=app_path(substr($relative,4));
            $contents=is_file($path)?file_get_contents($path):false;
            $readers[]=['module'=>$module,'source_present'=>$contents!==false,
                'legacy_header_reference'=>$contents!==false && str_contains($contents,'finance_journal_entries'),
                'legacy_line_reference'=>$contents!==false && str_contains($contents,'finance_journal_entry_lines'),
                'pt_header_reference'=>$contents!==false && str_contains($contents,'finance_pt_journal_entries'),
                'pt_line_reference'=>$contents!==false && str_contains($contents,'finance_pt_journal_lines'),
                'production_reader_switched'=>false];
        }
        $this->line(json_encode([
            'contract'=>'ERP-FIX-FINANCE-F15-A-HF04','mode'=>'CLI_READ_ONLY_NO_POST',
            'status'=>$findings===[]?'LOCAL_I16_I17_PREFLIGHT_PASS_READERS_UNSWITCHED'
                :'LOCAL_I16_I17_PREFLIGHT_REVIEW_REQUIRED',
            'company_code'=>$company,
            'supported_local_callbacks'=>['I16_F11_NATIVE_GR_ACCRUAL','I17_F10_NATIVE_COGS_VARIANCE_SPOIL'],
            'excluded'=>['I15_INTERCOMPANY_DUAL_PT_APB','LEGACY_I10_GP','I17_RECLASS_LEGACY',
                'REPOST_VERSION_2_PLUS','PRODUCTION_READER_SWITCH'],
            'lane'=>$lane,'required_tables_missing'=>$missing,'domain_event_status_counts'=>$counts,
            'pt_ledger_fixture_counts'=>$posted,'sample_gp'=>$sample,
            'remaining_reader_inventory'=>$readers,
            'reader_parity_certified'=>false,'production_reader_switched'=>false,
            'production_single_writer_switched'=>false,'findings'=>$findings,
            'database_writes'=>0,'gl_posted'=>false,
            'next'=>'Uji I16/I17 POST/reversal dan dependencies di local setelah backup & period OPEN; audit I12/I17/GP/GL/report terhadap PT posted, kemudian signoff terpisah. I15/APB tetap NO-GO.',
        ],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
        return self::SUCCESS;
    }
}
