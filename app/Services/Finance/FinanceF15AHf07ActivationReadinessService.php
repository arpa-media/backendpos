<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * F15-A-HF07 operational readiness, READ ONLY. This is not a cutover switch.
 * All local GP action previews delegate to the exact F15-A writer preflight;
 * they cannot turn an unaudited legacy/I15/APB draft into an eligible posting.
 */
final class FinanceF15AHf07ActivationReadinessService
{
    private const REQUIRED = [
        'finance_general_postings', 'finance_f03_gp_v11_draft_lines',
        'finance_pt_journal_entries', 'finance_pt_journal_lines',
        'finance_pt_general_posting_links', 'finance_general_posting_journals',
        'finance_f03_hf03_pt_domain_journal_refs',
        'finance_v1_i06_period_controls', 'finance_v11_company_coas',
    ];

    public function __construct(private readonly FinanceF15ALocalGpWriterService $writer) {}

    public function httpAllowed(): bool
    {
        $lane = $this->writer->laneStatus();
        return $lane['environment_is_local'] && $lane['database_is_local_pos_jaya']
            && $lane['mysql_loopback']
            && config('finance_f15a_hf07.http_readiness_enabled', false) === true;
    }

    public function audit(string $company, string $period, ?string $gpId = null,
        ?string $reverseDate = null): array
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, ['ALL', 'BKJB', 'MDMF', 'APB'], true)) {
            throw new InvalidArgumentException('Perusahaan harus ALL/BKJB/MDMF/APB.');
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $period)) {
            throw new InvalidArgumentException('Periode wajib YYYY-MM.');
        }
        if ($gpId !== null && !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $gpId)) {
            throw new InvalidArgumentException('ULID General Posting tidak valid.');
        }
        if ($reverseDate !== null && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $reverseDate)
            || !checkdate((int)substr($reverseDate, 5, 2), (int)substr($reverseDate, 8, 2),
                (int)substr($reverseDate, 0, 4)))) {
            throw new InvalidArgumentException('Tanggal reversal harus valid YYYY-MM-DD.');
        }

        $missing = array_values(array_filter(self::REQUIRED,
            static fn (string $table): bool => !Schema::hasTable($table)));
        $lane = $this->writer->laneStatus();
        $base = [
            'contract' => 'ERP-FIX-FINANCE-F15-A-HF07',
            'mode' => 'CLI_READ_ONLY_LOCAL_ACTIVATION_PREFLIGHT',
            'company_code' => $company, 'period_ym' => $period,
            'posting' => $gpId, 'local_lane' => $lane,
            'schema_missing' => $missing, 'database_writes' => 0,
            'legacy_journal_writes' => 0, 'gl_posted_by_audit' => false,
            'production_writer_armed' => false, 'production_cutover_approved' => false,
            'production_readers_switched' => false, 'accounting_certified' => false,
        ];
        if ($missing !== []) {
            return $base + [
                'status' => 'SAFE_STOP_MISSING_SCHEMA', 'local_first_post_ready' => false,
                'period_evidence' => [], 'gp_sample' => [], 'remaining_blockers' => ['MISSING_REQUIRED_TABLES'],
                'next' => 'Periksa migration:status. Tidak ada perubahan data.',
            ];
        }

        $companies = $company === 'ALL' ? ['BKJB', 'MDMF', 'APB'] : [$company];
        $periodEvidence = [];
        $periodsReady = true;
        foreach ($companies as $pt) {
            $row = DB::table('finance_v1_i06_period_controls')
                ->where('company_code', $pt)->where('period_ym', $period)
                ->first(['is_locked', 'approval_reference']);
            $approval = $row && mb_strlen(trim((string)$row->approval_reference)) >= 10;
            $ready = $row !== null && !(bool)$row->is_locked && $approval;
            $periodsReady = $periodsReady && $ready;
            $periodEvidence[] = [
                'company_code' => $pt, 'period_ym' => $period,
                'evidence_present' => $row !== null,
                'is_locked' => $row === null ? null : (bool)$row->is_locked,
                'approval_reference_present' => (bool)$approval,
                'explicitly_open_and_approved' => $ready,
            ];
        }

        $query = DB::table('finance_general_postings');
        if ($company !== 'ALL') $query->where('company_code', $company);
        if ($gpId !== null) $query->where('id', strtoupper($gpId));
        else $query->whereRaw('LEFT(business_date, 7) = ?', [$period]);
        $total = (clone $query)->count();
        $records = $query->orderBy('id')->limit(51)
            ->get(['id', 'company_code', 'status', 'posting_version', 'source_code',
                'source_fingerprint', 'business_date', 'journal_date', 'metadata']);
        $truncated = $total > 50;
        $rows = [];
        $eligible = 0;
        foreach ($records->take(50) as $gp) {
            $meta = json_decode((string)$gp->metadata, true);
            $native = is_array($meta) && ($meta['posting_mode'] ?? '') === 'V11_NATIVE_SNAPSHOT';
            $snapshotRows = DB::table('finance_f03_gp_v11_draft_lines')
                ->where('general_posting_id', $gp->id)->count();
            $legacy = DB::table('finance_general_posting_journals')
                ->where('general_posting_id', $gp->id)->exists();
            $ptLinks = DB::table('finance_pt_general_posting_links')
                ->where('general_posting_id', $gp->id)->count();
            $action = $gp->status === 'DRAFT' ? 'post'
                : ($gp->status === 'POSTED' ? 'reverse' : null);
            $preflight = null;
            if ($lane['enabled'] && $action !== null && in_array($gp->company_code, ['BKJB', 'MDMF'], true)) {
                if ($action !== 'reverse' || $reverseDate !== null) {
                    try {
                        $preflight = $this->writer->preflight((string)$gp->id, $action, $reverseDate);
                        if (($preflight['status'] ?? '') === 'ELIGIBLE_FOR_EXPLICIT_LOCAL_ACTION'
                            && $action === 'post') $eligible++;
                    } catch (Throwable $error) {
                        $preflight = ['status' => 'BLOCKED', 'blockers' => [$error->getMessage()],
                            'database_writes' => 0];
                    }
                }
            }
            $rows[] = [
                'gp_id' => (string)$gp->id, 'company_code' => (string)$gp->company_code,
                'status' => (string)$gp->status, 'posting_version' => (int)$gp->posting_version,
                'source_code' => (string)$gp->source_code,
                'native_f03_source' => $native, 'frozen_line_count' => $snapshotRows,
                'legacy_journal_history_present' => $legacy, 'pt_link_count' => $ptLinks,
                'local_action' => $action, 'preflight' => $preflight,
            ];
        }

        $ptCounts = [];
        foreach ($companies as $pt) {
            $ptCounts[] = [
                'company_code' => $pt,
                'pt_posted_journals_all_time' => DB::table('finance_pt_journal_entries')
                    ->where('company_code', $pt)->where('status', 'POSTED')->count(),
                'pt_posted_journals_this_period' => DB::table('finance_pt_journal_entries')
                    ->where('company_code', $pt)->where('status', 'POSTED')
                    ->where('journal_date', '>=', $period.'-01')
                    ->where('journal_date', '<', date('Y-m-d', strtotime($period.'-01 +1 month')))->count(),
            ];
        }
        $totalPosted = array_sum(array_column($ptCounts, 'pt_posted_journals_all_time'));
        $localPostReady = $lane['enabled'] && $periodsReady && $eligible > 0 && !$truncated;
        $blockers = [];
        if (!$lane['enabled']) $blockers[] = 'LOCAL_WRITER_OPT_IN_OR_MYSQL_LOOPBACK_GATE_OFF';
        if (!$periodsReady) $blockers[] = 'PERIOD_OPEN_WITH_APPROVAL_MISSING_FOR_SELECTED_PT';
        if ($eligible === 0) $blockers[] = 'NO_ELIGIBLE_NATIVE_FIRST_POST_IN_GP_SAMPLE';
        if ($truncated) $blockers[] = 'GP_SAMPLE_TRUNCATED_USE_POSTING_FILTER';
        if ($totalPosted === 0) $blockers[] = 'NO_POSTED_PT_FIXTURE_ACCOUNTING_PARITY_NOT_TESTABLE';
        // These are *independent* engineering, security, and human evidence
        // gates; a successful local first-post cannot clear them automatically.
        $blockers = array_merge($blockers, [
            'I15_NATIVE_TWO_PT_APB_WRITER_NOT_MIGRATED',
            'REPOST_V2_PLUS_NOT_SUPPORTED',
            'ACTIVE_I12_I17_GP_GL_REPORT_LEGACY_CONSUMERS_NOT_SWITCHED',
            'HTTP_SANCTUM_SPATIE_NEGATIVE_TESTS_PENDING',
            'OPENING_YEAR_END_TRIAL_BALANCE_AND_REVERSAL_SIGNOFF_PENDING',
            'FINANCE_CONTROLLER_DBA_CUTOVER_SIGNOFF_PENDING',
        ]);
        return $base + [
            'status' => $localPostReady ? 'LOCAL_NATIVE_FIRST_POST_PREFLIGHT_READY_CUTOVER_LOCKED'
                : 'LOCAL_ACTIVATION_REVIEW_REQUIRED_CUTOVER_LOCKED',
            'local_first_post_ready' => $localPostReady,
            'period_evidence' => $periodEvidence, 'selected_periods_all_open' => $periodsReady,
            'gp_total' => $total, 'gp_sample_truncated' => $truncated,
            'gp_sample' => $rows, 'eligible_local_first_posts_in_sample' => $eligible,
            'pt_fixture_evidence' => $ptCounts, 'remaining_blockers' => $blockers,
            'next' => $localPostReady
                ? 'GP native pada preflight eligible bisa diuji via UI lokal oleh aktor berizin, dengan backup dan negative HTTP test. Production tetap NO-GO.'
                : 'Review preflight GP, flag lokal, periode dan snapshot. I15/APB, repost, reader switch dan accounting signoff perlu pengembangan/sertifikasi tersendiri.',
        ];
    }
}
