<?php

namespace App\Console\Commands;

use App\Services\Finance\Fz05PurchasingPoService;
use Illuminate\Console\Command;
use Throwable;

/** Operator-only CLI. Read-only default; --apply can create a GP DRAFT, never GL POST. */
final class ErpFz05PurchasingPoAuditCommand extends Command
{
    protected $signature = 'erp:fz05-purchasing-po {--request= : Stock Request ULID} {--apply : Retry accrual GP DRAFT}';
    protected $description = 'Audit/retry FZ05 Stock Request PO DRAFT (no GL POST)';

    public function handle(Fz05PurchasingPoService $service): int
    {
        $requestId = strtoupper(trim((string)$this->option('request')));
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D',$requestId) !== 1) {
            $this->error('Gunakan --request=ULID Stock Request 26 karakter.');
            return self::FAILURE;
        }
        try {
            $before = $service->inspectStock($requestId);
            if (!$this->option('apply')) {
                $this->line(json_encode(['contract'=>'ERP-FZ05','mode'=>'READ_ONLY',
                    'status'=>'INSPECTED','data'=>$before], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
                return self::SUCCESS;
            }
            $staged = $service->stageStock($requestId);
            $this->line(json_encode(['contract'=>'ERP-FZ05','mode'=>'DRAFT_ONLY',
                'status'=>$staged['status']??'UNKNOWN','result'=>$staged,
                'gp_before'=>$before['gp_id'],'gl_posted'=>false], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
            return in_array($staged['status']??'', ['DRAFT_CREATED','SKIP_IDENTICAL'], true)
                ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $error) {
            $this->error('FZ05 SAFE_STOP: '.$error->getMessage());
            return self::FAILURE;
        }
    }
}
