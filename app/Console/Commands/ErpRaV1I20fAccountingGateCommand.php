<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpRaV1\ErpRaV1I20fControlledPostingService;
use App\Services\ErpRaV1\I17AccountingGateService;
use Illuminate\Console\Command;
use Throwable;

/** Read-only operator evidence: source -> GP -> GL -> existing per-PT reports. */
final class ErpRaV1I20fAccountingGateCommand extends Command
{
    protected $signature = 'erp-ra:i20f-accounting-gate
        {--company= : BKJB atau MDMF}
        {--request= : ULID PR atau Reimburse}
        {--from= : Mulai tanggal journal, YYYY-MM-DD; opsional}
        {--to= : Akhir tanggal journal, YYYY-MM-DD; opsional}
        {--json : Laporan JSON}';

    protected $description = 'Audit READ ONLY lengkap: batch GP/GL I20-F dan parity laporan I16/I17 per PT.';

    public function handle(ErpRaV1I20fControlledPostingService $posting,
        I17AccountingGateService $reports): int
    {
        $company = strtoupper(trim((string)$this->option('company')));
        $id = strtoupper(trim((string)$this->option('request')));
        $result = ['contract'=>'ERP-RA-V1-I20F','mode'=>'READ_ONLY',
            'database_writes'=>0,'new_permissions'=>0,'auto_post_gl'=>false,
            'runtime_http_verified'=>false,'uat_passed'=>false,'gate'=>'NO_GO_UAT'];
        try {
            $posted = $posting->auditPosted($company, $id);
            if ($posted['status'] === 'POSTED_GL_PARITY_CANDIDATE') {
                $dates = $posted['journal_dates'];
                sort($dates);
                $from = (string)($this->option('from') ?: reset($dates));
                $to = (string)($this->option('to') ?: end($dates));
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from)
                    || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $to) || $from > $to
                    || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > 31
                    || reset($dates) < $from || end($dates) > $to) {
                    $result['report_parity'] = ['status'=>'REPORT_DATE_SCOPE_REQUIRED',
                        'note'=>'Tanggal wajib mencakup semua GP dalam batch; maksimal 31 hari.'];
                } else {
                    $parity = $reports->audit($company, $from, $to, 'UNMARKING', null, true);
                    $result['report_parity'] = [
                        'status'=>$parity['status'], 'date_from'=>$from, 'date_to'=>$to,
                        'issues'=>$parity['issues'] ?? [],
                        'existing_report_match'=>$parity['legacy_parity']['status'] ?? 'UNKNOWN',
                        'dual_writer_overlap_count'=>$parity['dual_writer']['overlap_count'] ?? null,
                        'fingerprint'=>$parity['parity_fingerprint'] ?? null,
                    ];
                }
            } else {
                // Existing POSTED evidence is required before testing report parity.
                $result['report_parity'] = ['status'=>'SKIPPED_UNTIL_POSTED'];
                $draft = $posting->snapshot($company, $id);
                $result['draft_preflight'] = [
                    'status'=>$draft['status'], 'blockers'=>$draft['blockers'],
                    'expected_legs'=>$draft['expected_legs'],
                    'evidence_sha256'=>$draft['evidence_sha256'],
                    'post_enabled_for_pt'=>$draft['post_enabled_for_pt'],
                ];
            }
            $result = array_merge($result, $posted);
            $result['gate'] = 'NO_GO_UAT';
            $result['uat_passed'] = false;
            $result['next_step'] = 'Lakukan HTTP negative UAT dua role, audit I16/I17 sesuai periode dan sign-off Controller; NO_GO bukan PASS produksi.';
        } catch (Throwable $e) {
            $result['status'] = 'SAFE_STOP';
            $result['error'] = $e->getMessage();
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return ($result['status'] ?? '') === 'SAFE_STOP' ? self::FAILURE : self::SUCCESS;
    }
}
