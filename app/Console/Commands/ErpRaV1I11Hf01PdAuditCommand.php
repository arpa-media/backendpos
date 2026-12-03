<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpPdFixV1\I24PostingAuditService;
use App\Services\ErpPdFixV1\I26AdvanceHandoffService;
use App\Services\PurchasingV2\FundRequestV2I12BankGateService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Schema, Storage};
use InvalidArgumentException;
use Throwable;

/**
 * ERP-RA-V1-I11-HF01: supplemental, bounded, read-only diagnostic.
 * Never repairs a timeline, changes approval, completes GR, stages GP, or posts GL.
 * The original erp-ra:i11-pd-regression command is deliberately untouched.
 */
final class ErpRaV1I11Hf01PdAuditCommand extends Command
{
    protected $signature = 'erp-ra:i11-hf01-pd-audit
        {--company= : BKJB, MDMF, APB}
        {--request= : ULID PRv2}
        {--strict : Exit 2 while NO_GO (always until separately signed off)}
        {--json : Output JSON}';

    protected $description = 'I11-HF01: audit zero-based events, legacy vs I12 acceptance, private proof, Treasury and I24; READ_ONLY.';

    private const TABLES = [
        'pur_v2_requests', 'pur_v2_request_events', 'pur_v2_purchase_orders',
        'pur_v2_disbursements', 'pur_v2_goods_receipts', 'pur_v2_finance_settlements',
        'pur_v2_i12_completions', 'pur_v2_i11_acceptance_drafts',
        'pur_v2_i11_final_reviews', 'pur_v2_i12_posting_intents',
    ];

    public function handle(
        I24PostingAuditService $i24,
        I26AdvanceHandoffService $i26,
        FundRequestV2I12BankGateService $bankGate,
    ): int {
        $report = $this->base('', '');
        $report['status'] = 'SAFE_STOP';
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            $id = strtoupper(trim((string) $this->option('request')));
            if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)
                || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id)) {
                throw new InvalidArgumentException('Company dan ULID PRv2 harus valid.');
            }
            $report = $this->auditRequest($company, $id, $i24, $i26, $bankGate);
        } catch (Throwable $error) {
            // Do not expose SQL errors, bank details, storage paths, actor PII or env.
            $report['error_type'] = class_basename($error);
            $report['next_step'] = 'Periksa schema/prasyarat dan ulangi audit; jangan posting GL.';
        }
        $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        return $report['status'] === 'SAFE_STOP' || ($this->option('strict') && $report['gate'] !== 'GO') ? 2 : 0;
    }

    private function base(string $company, string $id): array
    {
        return [
            'contract' => 'ERP-RA-V1-I11-HF01', 'mode' => 'READ_ONLY',
            'company_code' => $company, 'request_id' => $id,
            'database_writes' => 0, 'new_permissions' => 0, 'auto_post_gl' => false,
            'runtime_http_verified' => false, 'uat_passed' => false, 'gate' => 'NO_GO',
        ];
    }

    private function auditRequest(
        string $company, string $id,
        I24PostingAuditService $i24,
        I26AdvanceHandoffService $i26,
        FundRequestV2I12BankGateService $bankGate,
    ): array {
        $base = $this->base($company, $id);
        $missing = array_values(array_filter(self::TABLES,
            static fn (string $table): bool => !Schema::hasTable($table)));
        if ($missing !== []) {
            return $base + ['status' => 'BLOCKED_SCHEMA', 'missing_tables' => $missing,
                'next_step' => 'Pastikan migrasi I11/I12 existing terpasang. Command ini tidak menjalankan migrasi.'];
        }
        $request = DB::table('pur_v2_requests')->where('id', $id)
            ->where('company_code', $company)->where('mode', 'PENGAJUAN')
            ->first(['id', 'status', 'company_code', 'lock_version']);
        if (!$request) {
            return $base + ['status' => 'NO_REQUEST_IN_SCOPE',
                'next_step' => 'Verifikasi ULID, PT dan mode PENGAJUAN tanpa melintasi scope PT.'];
        }

        $checks = [];
        $add = static function (string $code, string $status, string $note) use (&$checks): void {
            $checks[] = ['code' => $code, 'status' => $status, 'note' => $note];
        };
        $events = DB::table('pur_v2_request_events')->where('request_id', $id)
            ->orderBy('sequence_no')->limit(301)
            ->get(['id', 'sequence_no', 'action_code', 'to_status', 'metadata']);
        $count = $events->count();
        $sequenceOk = $count > 0 && $count <= 300;
        $expected = 0; // CREATE_DRAFT is event #0; lock_version starts at 0.
        foreach ($events as $event) {
            if ((int) $event->sequence_no !== $expected) $sequenceOk = false;
            $expected++;
        }
        $last = $events->last();
        if (!$last || (int) $request->lock_version !== (int) ($last->sequence_no ?? -1)
            || (string) $last->to_status !== (string) $request->status) {
            $sequenceOk = false;
        }
        $add('EVENT_SEQUENCE_ZERO_BASED', $sequenceOk ? 'PASS' : 'BLOCKED',
            'CREATE_DRAFT harus sequence_no=0; event 0..N-1 kontigu, lock_version dan status dokumen harus sesuai event terakhir (maks. 300).');

        $po = DB::table('pur_v2_purchase_orders')->where('request_id', $id)->first();
        $disbursement = DB::table('pur_v2_disbursements')->where('request_id', $id)->first();
        $gr = DB::table('pur_v2_goods_receipts')->where('request_id', $id)->first();
        $settlement = DB::table('pur_v2_finance_settlements')->where('request_id', $id)->first();
        $completion = DB::table('pur_v2_i12_completions')->where('request_id', $id)->first();
        $isCompleted = (string) $request->status === 'GR_COMPLETED';
        $model = 'NOT_YET_COMPLETED';
        $i12Status = $completion ? (string) $completion->status : null;
        $intents = [];

        if ($completion && ($gr || $settlement)) {
            $model = 'DUAL_COMPLETION_CONFLICT';
            $add('COMPLETION_MODEL', 'BLOCKED',
                'I12 completion dan GR/settlement canonical coexist; audit manual, jangan backfill/post.');
        } elseif ($completion) {
            $model = 'I12_ACCEPTANCE_ONLY';
            $draft = DB::table('pur_v2_i11_acceptance_drafts')
                ->where('id', (string) $completion->draft_id)->first();
            $review = DB::table('pur_v2_i11_final_reviews')
                ->where('id', (string) $completion->final_review_id)->first();
            $event = $events->first(static fn ($e): bool =>
                (string) $e->id === (string) $completion->completion_event_id
                && (string) $e->action_code === 'I12_ACCEPTANCE_COMPLETE'
                && (string) $e->to_status === 'GR_COMPLETED');
            $eventMetadata = $event ? json_decode((string) $event->metadata, true) : null;
            $sha = (string) $completion->locked_snapshot_sha256;
            $snapshotOk = preg_match('/^[a-f0-9]{64}$/D', $sha) === 1
                && $draft && $review
                && hash_equals($sha, (string) $draft->snapshot_sha256)
                && hash_equals($sha, (string) $review->snapshot_sha256);
            $chainOk = $isCompleted && (string) $completion->status === 'COMPLETED'
                && (string) $completion->company_code === $company
                && $draft && (string) $draft->request_id === $id
                && (string) $draft->company_code === $company
                && (string) $draft->status === 'COMPLETED'
                && (string) $draft->final_review_id === (string) $review?->id
                && (string) $draft->approved_by_user_id === (string) $review?->approver_user_id
                && $review && (string) $review->request_id === $id
                && (string) $review->company_code === $company
                && (string) $review->status === 'APPROVED'
                && (string) $review->reviewer_user_id !== (string) $review->approver_user_id
                && $event !== null && is_array($eventMetadata)
                && hash_equals($sha, (string) ($eventMetadata['snapshot_sha256'] ?? ''))
                && hash_equals((string) $completion->evidence_sha256,
                    (string) ($eventMetadata['evidence_sha256'] ?? ''))
                && $snapshotOk;
            $add('I12_ACCEPTANCE_CHAIN', $chainOk ? 'PASS' : 'BLOCKED',
                'Cek completion I12, event, final review dua role, draft COMPLETED, PT, dan SHA snapshot terkunci.');
            $intentRows = DB::table('pur_v2_i12_posting_intents')
                ->where('request_id', $id)->limit(11)
                ->get(['completion_id', 'company_code', 'leg_code', 'status', 'snapshot_sha256', 'general_posting_id']);
            $intentOk = $intentRows->count() > 0 && $intentRows->count() <= 10;
            foreach ($intentRows as $intent) {
                if ((string) $intent->completion_id !== (string) $completion->id
                    || (string) $intent->company_code !== $company
                    || !hash_equals($sha, (string) $intent->snapshot_sha256)) $intentOk = false;
                $intents[] = ['leg' => (string) $intent->leg_code, 'status' => (string) $intent->status,
                    'gp_linked' => $intent->general_posting_id !== null];
            }
            $add('I12_POSTING_INTENTS', $intentOk ? 'PASS' : 'BLOCKED',
                'Intent harus mereferensikan completion dan snapshot PT yang sama; bukan izin auto-post GL.');
            $add('I12_TO_I14_POSTING_BRIDGE', 'POLICY_HOLD',
                'I12 tidak membuat GR/settlement legacy. I14/I26 tidak otomatis kompatibel; keputusan policy + rekonsiliasi GL diperlukan.');
        } elseif ($gr || $settlement) {
            $model = 'CANONICAL_GR_SETTLEMENT';
            $legacyOk = $isCompleted && $gr && $settlement
                && (string) $gr->company_code === $company
                && (string) $gr->status === 'COMPLETED'
                && (string) $settlement->company_code === $company
                && in_array((string) $settlement->status, ['PENDING_POSTING', 'POSTED'], true);
            $add('LEGACY_GR_SETTLEMENT_CHAIN', $legacyOk ? 'PASS' : 'BLOCKED',
                'Jalur canonical mengharuskan GR COMPLETED dan settlement per PT.');
        } elseif ($isCompleted) {
            $model = 'GR_COMPLETED_WITHOUT_COMPLETION';
            $add('GR_COMPLETION_MISSING', 'BLOCKED',
                'Status GR_COMPLETED tetapi tidak ada completion I12 maupun GR canonical.');
        } else {
            $add('GR_COMPLETION_NOT_YET_DUE', 'PENDING_STAGE',
                'Request belum GR_COMPLETED; tidak diklasifikasikan sebagai kehilangan GR.');
        }

        $bank = ['status' => 'NOT_YET_RELEASED', 'reason' => null];
        $proof = ['status' => 'NOT_YET_RELEASED'];
        $lineage = 'NOT_YET_RELEASED';
        if ($disbursement && (string) $disbursement->status === 'RELEASED') {
            $companyMatch = (string) $disbursement->company_code === $company
                && $po && (string) $po->company_code === $company
                && (string) $po->status === 'RELEASED'
                && (string) $po->id === (string) $disbursement->purchase_order_id;
            $add('RELEASE_COMPANY_PO_CHAIN', $companyMatch ? 'PASS' : 'BLOCKED',
                'Transfer RELEASED harus terikat PO RELEASED pada PT dan request yang sama.');
            $bankState = $bankGate->inspect($company, (string) $disbursement->funding_treasury_account_id);
            $bank = ['status' => $bankState['ready'] ? 'READY' : 'BLOCKED',
                'reason' => $bankState['ready'] ? null : (string) $bankState['reason']];
            $add('TREASURY_SOURCE_IDENTITY_AND_BANK_COA', $bankState['ready'] ? 'PASS' : 'BLOCKED',
                'Validasi live Treasury bank identity + approved CoA BANK; bukan indikator integritas file proof.');
            try {
                $proof = $this->inspectPrivateProof($disbursement, $id);
            } catch (Throwable $ignored) {
                $proof = ['status' => 'BLOCKED'];
            }
            $add('PRIVATE_PROOF_SHA256', $proof['status'],
                'File privat dibaca lokal (path, MIME, size, SHA256 dan event release), terpisah dari BankGate.');
            if ($bankState['ready'] && $proof['status'] === 'PASS') {
                try {
                    $i26->assertProofIntegrity($disbursement, $id);
                    $i26->assertNoTreasuryDuplicate($disbursement);
                    $lineage = 'PASS';
                } catch (Throwable $ignored) {
                    $lineage = 'BLOCKED';
                }
            } else $lineage = 'SKIPPED_DEPENDENCY_BLOCKED';
            $add('I26_RELEASE_SNAPSHOT_DUPLICATE', $lineage,
                'I26 memeriksa snapshot bank/review/PO dan risiko duplikasi Treasury sesudah bank/proof lolos.');
        } elseif ($po && (string) $po->status === 'RELEASED') {
            $add('RELEASE_WITHOUT_DISBURSEMENT', 'BLOCKED',
                'PO RELEASED tetapi disbursement RELEASED tidak tersedia.');
        }

        // I24 is a separate accounting audit; warnings cannot be treated as proven event corruption.
        $i24Result = $i24->run($company, $id, 1);
        $i24Status = (string) ($i24Result['status'] ?? 'REVIEW_REQUIRED');
        $findings = [];
        foreach (($i24Result['findings'] ?? []) as $finding) {
            if (($finding['request_id'] ?? null) !== null
                && (string) $finding['request_id'] !== $id) continue;
            $findings[] = ['code' => (string) ($finding['code'] ?? 'UNKNOWN'),
                'severity' => (string) ($finding['severity'] ?? 'UNKNOWN')];
        }
        $mapping = [];
        foreach (($i24Result['records'] ?? []) as $record) {
            if ((string) ($record['request_id'] ?? '') === $id) {
                $mapping = (array) ($record['mapping'] ?? []);
                break;
            }
        }
        $add('I24_ACCOUNTING_LINEAGE', $i24Status === 'NO_DRIFT_IN_SAMPLED_ROWS' ? 'PASS' : 'REVIEW_REQUIRED',
            'Baca findings I24; warning NOT_STAGED dan blocker mapping bukan event-sequence drift.');
        $issues = array_values(array_filter($checks, static fn (array $check): bool =>
            in_array($check['status'], ['BLOCKED', 'REVIEW_REQUIRED', 'POLICY_HOLD'], true)));

        return $base + [
            'status' => $issues ? 'REVIEW_REQUIRED' : 'LINEAGE_CLEAN_UAT_REQUIRED',
            'request_status' => (string) $request->status,
            'event' => ['first_sequence' => $count ? (int) $events->first()->sequence_no : null,
                'last_sequence' => $last ? (int) $last->sequence_no : null,
                'count' => $count, 'lock_version' => (int) $request->lock_version],
            'completion_model' => $model, 'i12_completion_status' => $i12Status,
            'i12_posting_intents' => $intents,
            'legacy_gr_status' => $gr?->status,
            'legacy_settlement_status' => $settlement?->status,
            'treasury' => $bank, 'private_proof' => $proof, 'i26_lineage' => $lineage,
            'i24_status' => $i24Status, 'i24_mapping' => $mapping, 'i24_findings' => $findings,
            'checks' => $checks,
            'blockers_and_holds' => array_column($issues, 'code'),
            'manual_uat_required' => ['TWO_ROLE_TRANSFER', 'NEGATIVE_HTTP_MATRIX_SPATIE',
                'BANK_IDENTITY_CROSSWALK', 'I12_I14_POLICY_RECONCILIATION',
                'GR_TAX_FINAL', 'GP_GL_DUPLICATE_DENIAL'],
            'next_step' => 'Selesaikan Treasury identity + I14 mapping, rekonsiliasi model I12/I14, I24/I27 dan HTTP UAT; tetap NO_GO.',
        ];
    }

    private function inspectPrivateProof(object $disbursement, string $id): array
    {
        $path = (string) ($disbursement->proof_storage_path ?? '');
        $prefix = 'purchasing-v2/release/'.$id.'/';
        if (!str_starts_with($path, $prefix)
            || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}\.(?:pdf|jpg|png|webp)$/D',
                substr($path, strlen($prefix)))
            || !in_array((string) ($disbursement->proof_mime_type ?? ''),
                ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)
            || !preg_match('/^[a-f0-9]{64}$/D', (string) ($disbursement->proof_sha256 ?? ''))
            || !$disbursement->release_event_id) {
            return ['status' => 'BLOCKED'];
        }
        $file = Storage::disk('local')->path($path);
        $size = (int) ($disbursement->proof_size_bytes ?? 0);
        if (!is_file($file) || is_link($file) || $size < 1 || $size > 10485760
            || !Storage::disk('local')->exists($path) || filesize($file) !== $size
            || !hash_equals((string) $disbursement->proof_sha256, (string) hash_file('sha256', $file))) {
            return ['status' => 'BLOCKED'];
        }
        $release = DB::table('pur_v2_request_events')
            ->where('request_id', $id)->where('id', (string) $disbursement->release_event_id)
            ->where('action_code', 'RECORD_RELEASE')->exists();
        return ['status' => $release ? 'PASS' : 'BLOCKED'];
    }
}
