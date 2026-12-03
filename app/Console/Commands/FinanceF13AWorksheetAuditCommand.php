<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF13WorksheetService;
use Illuminate\Console\Command;
use Throwable;

/** Read-only sample. This is NOT opening/trial-balance certification. */
final class FinanceF13AWorksheetAuditCommand extends Command
{
    protected $signature = 'finance:f13a-audit {--company=ALL : BKJB/MDMF/APB/ALL} {--json : JSON output}';
    protected $description = 'Read-only V11 worksheet source/scope preflight, no postings or period writes';

    public function handle(FinanceF13WorksheetService $service): int
    {
        $company=strtoupper(trim((string)$this->option('company')));
        if (!in_array($company,['ALL','BKJB','MDMF','APB'],true)) {
            $this->error('PT tidak dikenal.'); return self::FAILURE;
        }
        $scope=$company==='ALL'?'ALL':'PT:'.$company;
        $today=now('Asia/Jakarta')->toDateString();
        try {
            $profit=$service->report('profit-loss',[
                'scope'=>$scope,'marking'=>'ALL','date_basis'=>'JOURNAL',
                'date_from'=>substr($today,0,4).'-01-01','date_to'=>$today,
                'compare_from'=>(date('Y',strtotime($today.' -1 year'))).'-01-01',
                'compare_to'=>date('Y-m-d',strtotime($today.' -1 year')),
            ]);
            $balance=$service->report('balance-sheet',[
                'scope'=>$scope,'marking'=>'ALL','as_of'=>$today,
                'compare_as_of'=>date('Y-m-d',strtotime($today.' -1 month')),
            ]);
            $result=['contract'=>'ERP-FIX-FINANCE-F13-A','mode'=>'READ_ONLY',
                'company'=>$company,'source'=>'PT_V11_POSTED_ONLY',
                'profit_loss_status'=>$profit['status'],'balance_sheet_status'=>$balance['status'],
                'balance_check'=>$balance['summary']['current']['balance_check'],
                'financial_statement_certified'=>false,'cash_flow_certified'=>false,
                'production_writer_armed'=>false,'database_writes'=>0,'gl_posted'=>false,
                'next'=>'Review posted PT journal fixtures, opening/year close, trial balance, access matrix negative, and F13-B cash mapping.'];
            $this->line(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch(Throwable $e) {
            $this->error(json_encode(['status'=>'READ_ONLY_PREFLIGHT_FAILED',
                'error'=>$e->getMessage(),'database_writes'=>0,'gl_posted'=>false],JSON_UNESCAPED_UNICODE));
            return self::FAILURE;
        }
    }
}
