<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF03Hf01LegacyDraftRecoveryService;
use Illuminate\Console\Command;
use Throwable;

final class FinanceF03Hf01RecoveryCommand extends Command
{
    protected $signature = 'finance:f03-hf01-recover
        {--company=BKJB : BKJB or MDMF}
        {--json : Machine-readable preview/result}
        {--apply : Manually recover audited, never-posted GP drafts}
        {--expected-count= : Exact number from the preview}
        {--plan-sha256= : Exact SHA-256 emitted by the preview}
        {--ack= : Must equal RECOVER_PRE_F03_DRAFTS_ONLY}';

    protected $description = 'F03-HF01 pre-existing V11 DRAFT recovery: SELECT-only preview, explicit atomic snapshot-only apply';

    public function handle(FinanceF03Hf01LegacyDraftRecoveryService $service): int
    {
        $apply = (bool) $this->option('apply');
        $report = [
            'contract' => 'ERP-FIX-FINANCE-F03-HF01',
            'mode' => $apply ? 'EXPLICIT_RECOVERY_APPLY' : 'READ_ONLY_PREVIEW',
            'status' => 'SAFE_STOP', 'database_writes' => 0,
            'gp_headers_updated' => 0, 'gl_posted' => false,
            'single_writer_gate' => 'LOCKED',
        ];
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            if (!$apply) {
                $plan = $service->plan($company);
                $report += [
                    'company_code' => $plan['company_code'],
                    'native_gp_seen' => $plan['native_gp_seen'],
                    'candidate_count' => $plan['candidate_count'],
                    'already_recovered_count' => $plan['already_recovered_count'],
                    'modern_f03_count' => $plan['modern_f03_count'],
                    'plan_sha256' => $plan['plan_sha256'],
                    'candidates' => array_map(static fn (array $row) => [
                        'gp_id' => $row['gp_id'],
                        'line_count' => count($row['lines']),
                        'debit' => $row['total_debit'],
                        'credit' => $row['total_debit'],
                        'snapshot_origin' => 'CURRENT_COA_AT_RECOVERY_NOT_HISTORICAL',
                    ], $plan['candidates']),
                    'findings' => $plan['findings'],
                ];
                $report['status'] = !$plan['all_candidates_valid']
                    ? 'REVIEW_REQUIRED_NO_WRITES'
                    : ($plan['candidate_count'] > 0
                        ? 'READY_FOR_MANUAL_RECOVERY_APPROVAL'
                        : 'NO_UNRECOVERED_PRE_F03_DRAFTS');
                $report['next'] = 'Jika semua kandidat tepat, jalankan --apply dengan --expected-count, --plan-sha256 dan --ack. Tidak ada POST/GL.';
            } else {
                $count = filter_var($this->option('expected-count'), FILTER_VALIDATE_INT);
                $sha = strtolower(trim((string) $this->option('plan-sha256')));
                if ((string) $this->option('ack') !== 'RECOVER_PRE_F03_DRAFTS_ONLY'
                    || $count === false || $count < 1 || $count > 100
                    || !preg_match('/^[a-f0-9]{64}$/D', $sha)) {
                    throw new \InvalidArgumentException('SAFE_STOP: butuh ACK eksplisit, jumlah tepat, dan SHA dari preview.');
                }
                $done = $service->apply($company, $count, $sha);
                $report += $done;
                $report['status'] = 'RECOVERED_DRAFT_SNAPSHOTS_ONLY';
                $report['database_writes'] = $done['recovered_line_count'] + $done['recovered_gp_count'];
                $report['next'] = 'Jalankan php artisan finance:f03-audit --company=ALL --json; pastikan tanpa findings. POST V11 tetap LOCKED.';
            }
        } catch (Throwable $error) {
            $report['reason'] = $error->getMessage();
        }
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return in_array($report['status'], [
            'READY_FOR_MANUAL_RECOVERY_APPROVAL', 'NO_UNRECOVERED_PRE_F03_DRAFTS',
            'RECOVERED_DRAFT_SNAPSHOTS_ONLY',
        ], true) ? self::SUCCESS : self::FAILURE;
    }
}
