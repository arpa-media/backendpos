<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF03V11GpDraftSnapshotService as Snapshots;
use App\Services\Finance\FinanceF03Hf01LegacyDraftRecoveryService as Recoveries;
use App\Services\Finance\PtJournalDraftPlanner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Only SELECT queries. Does not POST, backfill, repair, or arm V11 writer. */
final class FinanceF03GpReadOnlyAuditCommand extends Command
{
    protected $signature = 'finance:f03-audit
        {--company=ALL : ALL|BKJB|MDMF}
        {--limit=250 : Maximum native DRAFTs to inspect (1-1000)}
        {--json : Structured JSON output}';

    protected $description = 'Read-only F03 GP V11 frozen-line, company and accounting balance audit';

    public function handle(): int
    {
        $result = [
            'contract' => 'ERP-FIX-FINANCE-F03', 'mode' => 'READ_ONLY',
            'status' => 'SAFE_STOP', 'checked_drafts' => 0, 'findings' => [],
            'database_writes' => 0, 'gl_posted' => false,
            'single_writer_gate' => 'LOCKED', 'cutover_approved' => false,
            'callback_fk_runtime_verified' => false,
            'period_lock_runtime_verified' => false,
        ];
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
            if (!in_array($company, ['ALL', 'BKJB', 'MDMF'], true)
                || $limit === false || $limit < 1 || $limit > 1000) {
                throw new \InvalidArgumentException('Gunakan --company=ALL|BKJB|MDMF dan --limit=1..1000.');
            }
            foreach ([Snapshots::TABLE, Recoveries::EVIDENCE_TABLE,
                      'finance_general_postings', 'finance_general_posting_journals',
                      'finance_pt_journal_entries', 'finance_pt_general_posting_links'] as $table) {
                if (!Schema::hasTable($table)) throw new \RuntimeException("Tabel {$table} belum tersedia.");
            }
            $base = DB::table('finance_general_postings')
                ->where('source_key', 'like', 'ERP11:%')
                ->when($company !== 'ALL', fn ($q) => $q->where('company_code', $company));
            $total = (clone $base)->count();
            $result['native_gp_total'] = $total;
            $result['recovered_pre_f03_gp_verified'] = 0;
            $posts = (clone $base)->orderBy('id')->limit($limit)->get();
            $result['checked_drafts'] = $posts->count();
            $result['truncated'] = $total > $posts->count();
            if ($result['truncated']) $result['findings'][] = 'AUDIT_SAMPLE_LIMIT_REACHED';

            foreach ($posts as $post) {
                $errors = [];
                $meta = json_decode((string) $post->metadata, true);
                if (!is_array($meta) || ($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT') {
                    $errors[] = 'NOT_NATIVE_V11_SNAPSHOT';
                }
                if ($post->status !== 'DRAFT' || (int) $post->posting_version !== 0) {
                    $errors[] = 'NATIVE_GP_NOT_ZERO_VERSION_DRAFT';
                }
                if (DB::table('finance_pt_general_posting_links')->where('general_posting_id', $post->id)->exists()
                    || DB::table('finance_general_posting_journals')->where('general_posting_id', $post->id)->exists()) {
                    $errors[] = 'NATIVE_DRAFT_HAS_LEDGER_LINK';
                }
                $lines = DB::table(Snapshots::TABLE)
                    ->where('general_posting_id', $post->id)->orderBy('line_no')->get();
                $recovery = DB::table(Recoveries::EVIDENCE_TABLE)
                    ->where('general_posting_id', $post->id)->first();
                $snapshot = [];
                $debit = 0;
                $credit = 0;
                if ($lines->count() < 2 || $lines->count() > 100) {
                    $errors[] = 'MISSING_OR_INVALID_LINE_COUNT';
                }
                foreach ($lines as $index => $line) {
                    $canonical = [
                        'line_no' => $index + 1,
                        'company_code' => (string) $line->company_code,
                        'company_coa_id' => (string) $line->company_coa_id,
                        'account_code' => (string) $line->account_code,
                        'account_name' => (string) $line->account_name,
                        'account_type' => (string) $line->account_type,
                        'normal_balance' => (string) $line->normal_balance,
                        'debit' => (string) $line->debit,
                        'credit' => (string) $line->credit,
                        'description' => (string) ($line->description ?? ''),
                    ];
                    $snapshot[] = $canonical;
                    if ((int) $line->line_no !== $index + 1
                        || (string) $line->company_code !== (string) $post->company_code
                        || (string) $line->source_key !== (string) $post->source_key
                        || (int) $line->posting_version !== 0
                        || (string) $line->source_identity !== (string) ($meta['source_identity'] ?? '')
                        || (string) $line->business_date !== (string) $post->business_date
                        || (string) $line->journal_date !== (string) $post->journal_date
                        || !hash_equals((string) $post->source_fingerprint, (string) $line->source_fingerprint)
                        || !hash_equals((string) $line->line_sha256, Snapshots::lineHash($canonical))) {
                        $errors[] = 'LINE_LINEAGE_OR_HASH_MISMATCH';
                    }
                    $d = PtJournalDraftPlanner::decimalToCents($canonical['debit']);
                    $c = PtJournalDraftPlanner::decimalToCents($canonical['credit']);
                    if (($d === 0 && $c === 0) || ($d !== 0 && $c !== 0)) {
                        $errors[] = 'LINE_DEBIT_CREDIT_INVALID';
                    }
                    $debit += $d;
                    $credit += $c;
                }
                $sha = hash('sha256', json_encode(['company_code' => (string) $post->company_code, 'lines' => $snapshot],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $lineHashValid = !$lines->contains(fn ($line) => !hash_equals((string) $line->snapshot_sha256, $sha));
                if ($recovery) {
                    // PRE-F03 recovery is separately evidenced. Never rewrite
                    // the original GP metadata/fingerprint merely to pass F03.
                    $lineHashValid = $lineHashValid
                        && empty($meta['f03_snapshot_sha256'])
                        && (string) $recovery->company_code === (string) $post->company_code
                        && (int) $recovery->line_count === $lines->count()
                        && (string) $recovery->recovery_basis === 'PRE_F03_METADATA_WITH_CURRENT_COA'
                        && hash_equals((string) $recovery->original_metadata_sha256,
                            hash('sha256', (string) $post->metadata))
                        && hash_equals((string) $recovery->original_source_fingerprint, (string) $post->source_fingerprint)
                        && hash_equals((string) $recovery->snapshot_sha256, $sha);
                } else {
                    $lineHashValid = $lineHashValid
                        && hash_equals((string) ($meta['f03_snapshot_sha256'] ?? ''), $sha);
                }
                if (!$lineHashValid) {
                    $errors[] = 'FROZEN_SNAPSHOT_HASH_MISMATCH';
                }
                if ($debit <= 0 || $debit !== $credit) $errors[] = 'GP_NOT_BALANCED';
                if (PtJournalDraftPlanner::centsToDecimal($debit) !== (string) $post->amount) {
                    $errors[] = 'GP_TOTAL_NOT_EQUAL_LINES';
                }
                if ($recovery && $errors === []) $result['recovered_pre_f03_gp_verified']++;
                if ($errors !== []) $result['findings'][] = [
                    'gp_id' => (string) $post->id,
                    'errors' => array_values(array_unique($errors)),
                ];
            }
            $result['status'] = $total === 0
                ? 'SCHEMA_READY_NO_NATIVE_DRAFT_FOR_UAT'
                : ($result['findings'] === []
                    ? 'DRAFT_SNAPSHOT_AUDIT_PASS_CUTOVER_LOCKED'
                    : 'DRAFT_SNAPSHOT_AUDIT_REVIEW_REQUIRED');
            $result['next'] = 'Callback/FK, period, permission dan live parity harus lulus sebelum cutover PT writer; audit ini tidak mengizinkan POST.';
        } catch (Throwable $e) {
            $result['findings'][] = ['error' => $e->getMessage()];
        }
        $output = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($this->option('json')) $this->line($output);
        else $this->line($output);
        return in_array($result['status'], ['SCHEMA_READY_NO_NATIVE_DRAFT_FOR_UAT',
            'DRAFT_SNAPSHOT_AUDIT_PASS_CUTOVER_LOCKED'], true)
            ? self::SUCCESS : self::FAILURE;
    }
}
