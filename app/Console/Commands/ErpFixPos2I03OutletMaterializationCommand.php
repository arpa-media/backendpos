<?php

namespace App\Console\Commands;

use App\Services\ReportDailySummaryService;
use App\Services\Reporting\OutletMaterializationInitializer;
use App\Services\Reporting\ReportMonthlySummaryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ErpFixPos2I03OutletMaterializationCommand extends Command
{
    protected $signature = 'erp:fix-pos-2:i03-audit
        {--outlet= : Exact outlet code (mandatory; no all-outlet mode)}
        {--apply : Explicitly enqueue missing-only initialization for this outlet}
        {--json : Print JSON (default)}';
    protected $description = 'Audit or enqueue one outlet reporting materialization; read-only by default.';

    public function handle(OutletMaterializationInitializer $initializer, ReportDailySummaryService $daily, ReportMonthlySummaryService $monthly): int
    {
        $apply = (bool)$this->option('apply');
        try {
            $code = trim((string)$this->option('outlet'));
            if ($code === '' || !Schema::hasColumns('outlets',['id','code'])) {
                return $this->outputResult('SAFE_STOP_OUTLET_REQUIRED_OR_SCHEMA_NOT_READY',$apply,[],self::FAILURE);
            }
            $rows = DB::table('outlets')->whereRaw('LOWER(TRIM(code)) = ?', [mb_strtolower($code)])->limit(2)->get(['id']);
            if ($rows->count() !== 1) return $this->outputResult('SAFE_STOP_OUTLET_NOT_FOUND_OR_AMBIGUOUS',$apply,[],self::FAILURE);
            $id = (string)$rows->first()->id;
            $audit = $initializer->audit($id,$daily,$monthly);
            $status = (string)$audit['status'];
            if (!$apply || str_starts_with($status,'SAFE_STOP') || $status==='SKIPPED_NOT_ACTIVE_OUTLET') {
                return $this->outputResult($status,$apply,['audit'=>$audit],str_starts_with($status,'SAFE_STOP') ? self::FAILURE : self::SUCCESS);
            }
            if ($audit['coverage_ready'] ?? false) {
                // Do not rewrite valid generations or hide a parity anomaly.
                return $this->outputResult($status==='READ_ONLY_DATA_REVIEW'?'SAFE_STOP_DATA_REVIEW':'ALREADY_READY',$apply,['audit'=>$audit],$status==='READ_ONLY_DATA_REVIEW'?self::FAILURE:self::SUCCESS);
            }
            $queued = $initializer->enqueue($id);
            return $this->outputResult($queued['status'],$apply,['audit'=>$audit,'initialization'=>$queued,
                'next'=>'Wait for the existing reporting scheduler and worker; rerun this audit without --apply.'],
                str_starts_with($queued['status'],'SAFE_STOP') ? self::FAILURE : self::SUCCESS,
                $queued['status'] === 'QUEUED' ? 1 : 0);
        } catch (Throwable $e) {
            // Do not expose credentials or bindings from a live SQL exception.
            return $this->outputResult('SAFE_STOP_AUDIT_OR_ENQUEUE_ERROR',$apply,['error_type'=>get_class($e)],self::FAILURE);
        }
    }

    private function outputResult(string $status,bool $apply,array $body,int $exit=self::SUCCESS,int $requestsCreated=0): int
    {
        $this->line(json_encode([
            'contract'=>'ERP-FIX-POS-2-V1-I03-OUTLET-MATERIALIZATION',
            'mode'=>$apply?'APPLY_QUEUE_ONLY':'READ_ONLY','status'=>$status,
            'recovery_requests_created'=>$requestsCreated,'sales_writes'=>0,'summary_writes_by_command'=>0,
        ]+$body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        return $exit;
    }
}
