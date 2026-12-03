<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF13BCashRuleService;
use App\Services\Finance\FinanceF13WorksheetService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Evidence-only accounting audit, never certifies cutover. */
final class FinanceF13BCashFlowAuditCommand extends Command
{
    protected $signature='finance:f13b-audit {--company=BKJB} {--period=2026-11} {--json}';
    protected $description='F13-B cash-flow mapping / posted-journal worksheet READ ONLY';

    public function handle(FinanceF13WorksheetService $worksheets): int
    {
        $company=strtoupper((string)$this->option('company'));
        $period=(string)$this->option('period');
        if(!in_array($company,FinanceF13BCashRuleService::COMPANIES,true)
            || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$period)) {
            $this->error('Gunakan --company=BKJB|MDMF|APB dan --period=YYYY-MM.');return self::FAILURE;
        }
        $result=['contract'=>'ERP-FIX-FINANCE-F13-B','mode'=>'CLI_READ_ONLY',
            'company_code'=>$company,'period'=>$period,'database_writes'=>0,
            'gl_posted'=>false,'single_writer_gate'=>'LOCKED','accounting_certified'=>false];
        try {
            $ready=Schema::hasTable('finance_f13_cash_flow_rules')
                && Schema::hasTable('finance_f13_cash_flow_rule_audits');
            $result['mapping_schema_ready']=$ready;
            if($ready) {
                $result['rule_count']=DB::table('finance_f13_cash_flow_rules')->where('company_code',$company)->count();
                $result['cash_account_count']=DB::table('finance_f13_cash_flow_rules')->where('company_code',$company)
                    ->where('is_cash_account',true)->count();
            }
            $from=$period.'-01';$to=date('Y-m-t',strtotime($from));
            $compareFrom=date('Y-m-01',strtotime($from.' -1 month'));
            $compareTo=date('Y-m-t',strtotime($compareFrom));
            $report=$worksheets->report('cash-flow',['scope'=>'PT:'.$company,'marking'=>'ALL',
                'date_from'=>$from,'date_to'=>$to,'compare_from'=>$compareFrom,'compare_to'=>$compareTo]);
            $result['status']=$report['status'];$result['posted_journal_count']=$report['posted_journal_count'];
            $result['findings']=$report['findings'];$result['summary']=$report['summary'];
        } catch(Throwable $e) {
            $result['status']='READ_ONLY_PRECHECK_FAILED';$result['findings']=[$e->getMessage()];
        }
        $result['next']='Lengkapi mapping, uji periode/reversal/Spatie HTTP dan rekonsiliasi cash-vs-GL dengan Finance Controller. POST PT tetap LOCKED.';
        $this->line(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
        return self::SUCCESS;
    }
}
