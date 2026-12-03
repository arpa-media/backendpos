<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpFixPostingPurchasing\I01V2ResetService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * I01-HF02: one-step disposal of the EXACT 4 dummy V2 requests / 109 rows
 * already audited by the operator. Deliberately no backup or prepare plan.
 * NEVER suppress posted GL, stock, cross-PT, FK, legacy or master blockers.
 */
final class ErpFixPostingPurchasingI01Hf02DirectDummyResetCommand extends Command
{
    private const CONTRACT = 'ERP-FIX-POSTING-PURCHASING-I01-HF02';
    private const DUMMY_BLOCKER = 'BANK_FUNDS_RELEASED_MUST_RECONCILE: pur_v2_disbursements';
    private const CONFIRM = 'HAPUS 4 PENGAJUAN V2 TANPA BACKUP';

    private const EXPECTED_BREAKDOWN = [
        'BKJB|PENGAJUAN|GR_COMPLETED' => 1,
        'BKJB|PENGAJUAN|PO_ISSUED' => 2,
        'MDMF|PENGAJUAN|FUNDS_RELEASED' => 1,
    ];

    private const EXPECTED_TABLES = [
        'finance_pd_v2_cross_code_reviews' => 1,
        'pd_v2_request_vendor_bindings' => 3,
        'pd_v2_request_vendor_events' => 3,
        'pur_v2_ap_liabilities' => 4,
        'pur_v2_approval_tasks' => 14,
        'pur_v2_disbursements' => 2,
        'pur_v2_finance_reviews' => 4,
        'pur_v2_i09_reviewer_snapshots' => 1,
        'pur_v2_i11_acceptance_drafts' => 1,
        'pur_v2_i11_final_reviews' => 1,
        'pur_v2_i12_completions' => 1,
        'pur_v2_i12_posting_intents' => 2,
        'pur_v2_purchase_orders' => 4,
        'pur_v2_realization_documents' => 2,
        'pur_v2_realization_lines' => 1,
        'pur_v2_realizations' => 1,
        'pur_v2_request_attachments' => 4,
        'pur_v2_request_events' => 47,
        'pur_v2_request_items' => 4,
        'pur_v2_requests' => 4,
        'pur_v2_tax_approval_decisions' => 1,
        'pur_v2_tax_documents' => 3,
        'pur_v2_tax_reviews' => 1,
    ];

    protected $signature = 'erp:fix-purchasing-i01-hf02-direct-reset
        {--preview : Read-only default; reports precisely which dummy V2 rows would be deleted}
        {--execute : Delete the exact known dummy V2 rows in a single transaction, WITHOUT backup}
        {--ack-dummy-funds : Explicitly confirm released funds were dummy and no bank money moved}
        {--ack-production : Explicitly approve this no-backup deletion on production}
        {--confirm= : Exact text HAPUS 4 PENGAJUAN V2 TANPA BACKUP}
        {--json : Machine-readable result}';

    protected $description = 'I01-HF02: single-step, NO BACKUP, exact 4-request / 109-row dummy V2 reset; legacy/master protected.';

    public function handle(I01V2ResetService $service): int
    {
        try {
            if ($this->option('preview') && $this->option('execute')) {
                throw new RuntimeException('Pilih salah satu --preview atau --execute.');
            }
            if (!$this->option('execute')) {
                $report = $this->inventory($service,(bool)$this->option('ack-dummy-funds'));
                $this->outputReport($report['direct_delete_ready'] ? 'READY_TO_DELETE_NO_BACKUP' : 'SAFE_STOP',
                    $report,'READ_ONLY; tidak ada database writes.');
                return $report['direct_delete_ready'] ? self::SUCCESS : self::FAILURE;
            }

            if (!(bool)$this->option('ack-dummy-funds')) {
                throw new RuntimeException('Wajib --ack-dummy-funds: semua RELEASED target harus dummy.');
            }
            if (app()->environment('production') && !(bool)$this->option('ack-production')) {
                throw new RuntimeException('Production memerlukan --ack-production.');
            }
            if ((string)$this->option('confirm') !== self::CONFIRM) {
                throw new RuntimeException('Konfirmasi TANPA BACKUP tidak tepat.');
            }

            $outcome = DB::transaction(function () use ($service): array {
                // Lock roots, rescan the LIVE dependency graph, and delete within
                // the SAME transaction. A changed row count or new link fails closed.
                DB::table('pur_v2_requests')->whereIn('mode',I01V2ResetService::MODES)
                    ->orderBy('id')->lockForUpdate()->get(['id']);
                $report = $this->inventory($service,true);
                if (!$report['direct_delete_ready']) {
                    return ['status'=>'SAFE_STOP','report'=>$report,'result'=>[]];
                }
                $deleted = $service->deleteSelected($report);
                $verified = $service->remaining($report);
                if (!$verified['zero'] || array_sum($deleted) !== 109) {
                    throw new RuntimeException('DELETE_VERIFICATION_FAILED: semua DELETE di-ROLLBACK.');
                }
                return ['status'=>'EXECUTED_VERIFIED_ZERO_NO_BACKUP','report'=>$report,
                    'result'=>['deleted_rows'=>array_sum($deleted),
                        'deleted_by_table'=>$deleted,'verification'=>$verified]];
            },1);

            $this->outputReport($outcome['status'],$outcome['report'],
                $outcome['status']==='SAFE_STOP'
                    ? 'Perubahan/dependensi terdeteksi; tidak ada penghapusan.'
                    : '109 baris dummy V2 dihapus dan verified nol. TANPA BACKUP; tidak dapat dipulihkan otomatis.',
                $outcome['result']);
            return $outcome['status']==='SAFE_STOP' ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $this->outputReport('SAFE_STOP',null,$e->getMessage());
            return self::FAILURE;
        }
    }

    private function inventory(I01V2ResetService $service,bool $ackDummy): array
    {
        $report = $service->inspect();
        $originalBlockers = $report['blockers'];
        $knownDummyBlocker = in_array(self::DUMMY_BLOCKER,$originalBlockers,true);
        $report['contract'] = self::CONTRACT;
        $report['overridden_blockers'] = [];
        if ($ackDummy && $knownDummyBlocker) {
            $report['blockers'] = array_values(array_filter($originalBlockers,
                static fn(string $blocker):bool=>$blocker!==self::DUMMY_BLOCKER));
            $report['overridden_blockers'] = [self::DUMMY_BLOCKER];
            $report['warnings'][] = 'DUMMY_FUNDS_ACKNOWLEDGED_NO_BACKUP: no real bank funds moved.';
        }
        $sameAudit = $report['database']==='pos_jaya'
            && $report['root_count']===4
            && $report['total_rows']===109
            && $report['root_breakdown']===self::EXPECTED_BREAKDOWN
            && $report['tables']===self::EXPECTED_TABLES;
        $report['expected_audit_match'] = $sameAudit;
        $report['direct_delete_ready'] = $ackDummy && $knownDummyBlocker
            && $sameAudit && $report['blockers']===[];
        // Required by the existing I01 exact-row delete service.
        $report['safe_to_prepare'] = $report['direct_delete_ready'];
        if (!$sameAudit) {
            $report['blockers'][] = 'KNOWN_DUMMY_SNAPSHOT_CHANGED: expected exactly 4 requests, 109 rows and matching PT/table breakdown.';
        }
        return $report;
    }

    private function outputReport(string $status,?array $report,string $message,array $extra=[]): void
    {
        $data = [
            'contract'=>self::CONTRACT,'mode'=>'V2_DUMMY_NO_BACKUP','scope'=>'A_V2_ONLY',
            'status'=>$status,'message'=>$message,
            'database'=>$report['database']??null,'environment'=>$report['environment']??null,
            'request_count'=>$report['root_count']??null,
            'transaction_rows'=>$report['total_rows']??null,
            'expected_audit_match'=>$report['expected_audit_match']??null,
            'root_breakdown'=>$report['root_breakdown']??[],
            'rows_by_table'=>$report['tables']??[],
            'overridden_blockers'=>$report['overridden_blockers']??[],
            'blockers'=>$report['blockers']??[],'warnings'=>$report['warnings']??[],
            'backup_required'=>false,'legacy_deleted'=>0,'master_deleted'=>0,
        ] + $extra;
        if ($this->option('json')) {
            $this->line(json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            return;
        }
        $this->info(self::CONTRACT.' / '.$status);
        $this->line($message);
        $this->line('Requests: '.($data['request_count']??'-').' | Rows: '.($data['transaction_rows']??'-'));
        foreach ($data['blockers'] as $issue) $this->error('[BLOCK] '.$issue);
        foreach ($data['warnings'] as $issue) $this->warn('[WARN] '.$issue);
        foreach ($extra as $key=>$value) {
            $this->line($key.': '.(is_scalar($value)?(string)$value:json_encode($value)));
        }
    }
}
