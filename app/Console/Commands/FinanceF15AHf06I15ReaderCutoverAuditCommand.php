<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF15AHf06I15ReaderCutoverGateService;
use Illuminate\Console\Command;
use Throwable;

/** No --apply option, no writes and no synthetic intercompany journals. */
final class FinanceF15AHf06I15ReaderCutoverAuditCommand extends Command
{
    protected $signature='finance:f15a-hf06-audit {--company=ALL} {--request=} {--from=2026-01-01} {--to=2026-11-30} {--include-parity} {--json}';
    protected $description='Read-only I15 BKJB/MDMF–APB two-company source and PT reader cutover gate';

    public function handle(FinanceF15AHf06I15ReaderCutoverGateService $audit): int
    {
        try{
            $result=$audit->audit([
                'company'=>$this->option('company'),
                'request'=>$this->option('request'),
                'from'=>$this->option('from'),
                'to'=>$this->option('to'),
                'include_parity'=>$this->option('include-parity'),
            ]);
            $this->line(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        }catch(Throwable $e){
            $this->line(json_encode([
                'contract'=>'ERP-FIX-FINANCE-F15-A-HF06','mode'=>'CLI_READ_ONLY_SAFE_STOP',
                'status'=>'SAFE_STOP_REVIEW_REQUIRED','message'=>$e->getMessage(),
                'database_writes'=>0,'gl_posted'=>false,'production_writer_armed'=>false,
            ],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
            return self::FAILURE;
        }
    }
}
