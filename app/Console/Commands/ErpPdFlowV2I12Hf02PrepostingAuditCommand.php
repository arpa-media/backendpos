<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpPdFixV1\ErpPdFlowV2I12Hf02PrepostingReconciliationService;
use Illuminate\Console\Command;
use Throwable;

/** CLI operator only; DOES NOT impersonate a Finance HTTP account. */
final class ErpPdFlowV2I12Hf02PrepostingAuditCommand extends Command
{
    protected $signature='erp-pd:v2-i12-hf02-preposting-audit {--company=} {--request=} {--json}';
    protected $description='Read-only I12 complete, Policy B CoA bridge, bank, GP/GL duplicate and signoff preflight.';

    public function handle(ErpPdFlowV2I12Hf02PrepostingReconciliationService $service):int
    {
        $company=strtoupper(trim((string)$this->option('company')));
        $id=trim((string)$this->option('request'));
        if(!in_array($company,['BKJB','MDMF','APB'],true)
            ||preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$id)!==1){
            $this->error('Wajib --company=BKJB|MDMF|APB --request=ULID26. Tidak tersedia scan database-wide.');
            return self::FAILURE;
        }
        try{
            $report=$service->cli($company,$id);
            $this->line(json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        }catch(Throwable $e){
            $this->error('I12-HF02 READ_ONLY SAFE STOP: '.$e->getMessage());return self::FAILURE;
        }
    }
}
