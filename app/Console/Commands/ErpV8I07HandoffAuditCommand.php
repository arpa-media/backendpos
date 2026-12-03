<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PurchasingV2\FundRequestV2;
use App\Services\PurchasingV2\ErpV8I07PayoutEvidenceService;
use App\Services\PurchasingV2\FundRequestV2V7I07FinanceProofService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Read-only auditor; this command has no mutation and never calls an approval endpoint. */
final class ErpV8I07HandoffAuditCommand extends Command
{
    protected $signature = 'erp-v8:dana-i07-handoff-audit
        {--request= : One PRv2 request ULID}
        {--mode=ALL : ALL, PENGAJUAN or REIMBURSE}
        {--limit=100 : Maximum rows to inspect (1..500)}
        {--format=text : text or json}';

    protected $description = 'ERP V8 I07 read-only GA/Finance handoff, task and payout readiness audit';

    public function handle(
        ErpV8I07PayoutEvidenceService $payout,
        FundRequestV2V7I07FinanceProofService $financeProof
    ): int {
        $mode = strtoupper(trim((string) $this->option('mode')));
        $format = strtolower(trim((string) $this->option('format')));
        $requestId = trim((string) $this->option('request'));
        if (!in_array($mode, ['ALL','PENGAJUAN','REIMBURSE'], true)
            || !in_array($format, ['text','json'], true)
            || ($requestId !== '' && !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $requestId))) {
            $this->error('Parameter --mode/--format/--request tidak valid.');
            return self::FAILURE;
        }
        $limit = (int) $this->option('limit');
        if ($limit < 1 || $limit > 500) {
            $this->error('Limit harus 1..500.');
            return self::FAILURE;
        }
        $required = ['pur_v2_requests', 'pur_v2_request_events', 'pur_v2_approval_tasks',
            'pur_v2_purchase_orders', 'pur_v2_finance_reviews', 'pur_v2_reimbursements'];
        foreach ($required as $table) {
            if (!Schema::hasTable($table)) {
                $this->error('Missing table: '.$table.'; hentikan audit tanpa migrasi otomatis.');
                return self::FAILURE;
            }
        }
        $states = ['GA_REVIEW', 'FINANCE_REVIEW', 'FINANCE_APPROVAL', 'PO_ISSUED', 'APPROVED_FOR_PAYMENT'];
        $q = FundRequestV2::query();
        if ($requestId !== '') $q->whereKey(strtoupper($requestId));
        else $q->whereIn('status', $states);
        if ($mode !== 'ALL') $q->where('mode', $mode);
        $rows = $q->orderByDesc('status_changed_at')->orderByDesc('id')->limit($limit)->get();
        $items = []; $counts = ['ready'=>0, 'blocked'=>0, 'not_target_stage'=>0];
        foreach ($rows as $doc) {
            $stage = (string) $doc->status;
            try {
                if (in_array($stage, ['PO_ISSUED', 'APPROVED_FOR_PAYMENT'], true)) {
                    $result = $payout->inspect($doc);
                    $code = (string) $result['code'];
                    $ready = (bool) $result['ready'];
                    $reason = (string) $result['reason'];
                } elseif (in_array($stage, ['GA_REVIEW','FINANCE_REVIEW','FINANCE_APPROVAL'], true)) {
                    $result = $financeProof->inspect($doc, $stage);
                    $ready = (bool) $result['ready'];
                    $code = $ready ? 'READY' : 'FINANCE_HANDOFF_INVALID';
                    $reason = (string) $result['reason'];
                } else {
                    $ready = false; $code = 'NOT_TARGET_STAGE'; $reason = 'Di luar tahap pemeriksaan I07.';
                }
            } catch (Throwable $e) {
                $ready = false; $code = 'INSPECTION_ERROR';
                $reason = 'Audit gagal (' . class_basename($e) . '); periksa log backend.';
            }
            $bucket = $code === 'NOT_TARGET_STAGE' ? 'not_target_stage' : ($ready ? 'ready' : 'blocked');
            $counts[$bucket]++;
            $items[] = ['request_id'=>(string) $doc->getKey(), 'mode'=>(string) $doc->mode,
                'company_code'=>(string) $doc->company_code, 'chamber_code'=>(string) $doc->source_chamber,
                'status'=>$stage, 'ready'=>$ready, 'code'=>$code, 'reason'=>$reason];
        }
        $payload = ['probe'=>'ERP-V8-I07', 'read_only'=>true, 'checked'=>count($items),
            'limit'=>$limit, 'counts'=>$counts, 'items'=>$items];
        if ($format === 'json') $this->line(json_encode($payload, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
        else {
            $this->line('ERP V8 I07 — READ-ONLY GA/FINANCE HANDOFF / NO DB MUTATION');
            foreach ($items as $row) {
                $this->line($row['request_id'].' ['.$row['mode'].'] '.$row['company_code'].'/'
                    .$row['chamber_code'].' '.$row['status'].' '.($row['ready']?'READY':'BLOCKED').' '.$row['code']
                    .($row['reason'] ? ' — '.$row['reason'] : ''));
            }
            $this->line('SUMMARY '.json_encode($counts));
            $this->line('Tidak ada task, approval, pembayaran, jurnal, permission, atau data yang diubah.');
        }
        return self::SUCCESS;
    }
}
