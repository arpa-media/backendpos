<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpFixPostingPurchasing\I02MappingReadinessService;
use Illuminate\Console\Command;
use Throwable;

/** Read-only I02 COA readiness. No user/permission edits and no GP/GL writes. */
final class ErpFixPostingPurchasingI02CoaAuditCommand extends Command
{
    protected $signature = 'erp:fix-purchasing-i02-coa-audit
        {--company=ALL : ALL, BKJB, or MDMF}
        {--json : Output the full structured audit}';

    protected $description = 'I02: READ_ONLY unified PT COA/bridge/treasury readiness for V2 Purchasing and Reimburse.';

    public function handle(I02MappingReadinessService $service): int
    {
        $company=strtoupper(trim((string)$this->option('company')));
        try {
            if (!in_array($company,['ALL','BKJB','MDMF'],true)) {
                throw new \InvalidArgumentException('Gunakan --company=ALL|BKJB|MDMF.');
            }
            $result=$service->inspect($company);
            $this->renderResult($result);
            // Missing mapping is a valid audit result, not a CLI execution error.
            return $result['status']==='SAFE_STOP_SCHEMA' ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $this->renderResult([
                'contract'=>I02MappingReadinessService::CONTRACT,
                'mode'=>'READ_ONLY','database_writes'=>0,
                'status'=>'SAFE_STOP','message'=>'Audit berhenti: '.class_basename($error),
            ]);
            return self::FAILURE;
        }
    }

    private function renderResult(array $result): void
    {
        if ((bool)$this->option('json')) {
            $this->line(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES
                |JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            return;
        }
        $this->info(($result['contract']??'I02').' / '.($result['status']??'UNKNOWN'));
        $this->line('READ_ONLY · database writes: 0');
        $this->line('Mapping gaps: '.($result['gap_count']??'-'));
        $this->line('Warnings: '.($result['warning_count']??'-'));
        $this->line('Untuk detail, gunakan --json.');
    }
}
