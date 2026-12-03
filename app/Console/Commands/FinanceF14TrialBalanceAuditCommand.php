<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF14TrialBalanceService;
use Illuminate\Console\Command;
use Throwable;

/** Evidence-only; never auto-post, reverse or approve a period. */
final class FinanceF14TrialBalanceAuditCommand extends Command
{
    protected $signature='finance:f14-audit {--company=ALL} {--from=} {--to=} {--json}';
    protected $description='Read-only PT V11 Trial Balance and posted-journal integrity';

    public function handle(FinanceF14TrialBalanceService $trial): int
    {
        $company=strtoupper((string)$this->option('company'));
        $from=(string)($this->option('from')?:date('Y-01-01'));
        $to=(string)($this->option('to')?:date('Y-m-d'));
        $validDate=static fn(string $d):bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/D',$d)
            && strtotime($d)!==false && date('Y-m-d',strtotime($d))===$d;
        if(!in_array($company,['ALL','BKJB','MDMF','APB'],true)
            || !$validDate($from)||!$validDate($to)||$from>$to) {
            $this->error('Gunakan --company=ALL|BKJB|MDMF|APB --from=YYYY-MM-DD --to=YYYY-MM-DD.');
            return self::FAILURE;
        }
        $out=['contract'=>'ERP-FIX-FINANCE-F14-A','mode'=>'CLI_READ_ONLY',
            'scope'=>$company,'date_from'=>$from,'date_to'=>$to,
            'database_writes'=>0,'gl_posted'=>false,
            'single_writer_gate'=>'LOCKED','accounting_certified'=>false];
        try {
            $r=$trial->report(['scope'=>$company==='ALL'?'ALL':'PT:'.$company,
                'marking'=>'ALL','date_from'=>$from,'date_to'=>$to]);
            $out['status']=$r['status'];$out['posted_journals']=$r['posted_journals'];
            $out['period_posted_journals']=$r['period_posted_journals'];
            $out['total_account_rows']=count($r['rows']);
            $out['totals']=$r['totals'];$out['by_company']=$r['by_company'];
            $out['journal_findings']=$r['journal_findings'];
            $out['period_evidence']=$r['period_evidence'];
        } catch(Throwable $e) {
            $out['status']='READ_ONLY_AUDIT_FAILED';$out['findings']=[$e->getMessage()];
        }
        $out['next']='Perlu posted/reversed fixture, approval saldo awal dan HTTP negative Spatie sebelum sertifikasi; PT POST tetap LOCKED.';
        $this->line(json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
        return self::SUCCESS;
    }
}
