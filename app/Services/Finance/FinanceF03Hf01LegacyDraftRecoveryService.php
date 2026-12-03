<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Recovers pre-F03 GP DRAFT line evidence from existing GP metadata.
 * Never touches GP header/fingerprint, source documents, posted journals or GL.
 * Account code/name/type snapshots reflect the CoA AT RECOVERY, not at creation.
 */
final class FinanceF03Hf01LegacyDraftRecoveryService
{
    public const EVIDENCE_TABLE = 'finance_f03_hf01_draft_recoveries';
    private const MAX_DOCS = 100;
    private const PRE_F03_CUTOFF = '2026-11-29 00:00:00';

    public function plan(string $company, bool $lock = false): array
    {
        $this->assertSchema();
        $company = strtoupper(trim($company));
        if (!in_array($company, ['BKJB', 'MDMF'], true)) {
            throw new InvalidArgumentException('Gunakan --company=BKJB atau --company=MDMF.');
        }
        if ($lock && DB::connection()->transactionLevel() < 1) {
            throw new LogicException('Recovery APPLY hanya boleh dijalankan di dalam DB transaction.');
        }

        $q = DB::table('finance_general_postings')->where('company_code', $company)
            ->where('source_key', 'like', 'ERP11:%')->orderBy('id');
        if ($lock) $q->lockForUpdate();
        $posts = $q->limit(self::MAX_DOCS + 1)->get();
        if ($posts->count() > self::MAX_DOCS) {
            throw new LogicException('Lebih dari 100 native GP: wajib audit berbatas dan tidak melakukan bulk recovery.');
        }

        $candidates = [];
        $findings = [];
        $already = 0;
        $modern = 0;
        foreach ($posts as $gp) {
            $hasLines = DB::table(FinanceF03V11GpDraftSnapshotService::TABLE)
                ->where('general_posting_id', $gp->id)->exists();
            $evidence = DB::table(self::EVIDENCE_TABLE)->where('general_posting_id', $gp->id)->first();
            $metadata = json_decode((string) $gp->metadata, true);

            if ($hasLines) {
                if ($evidence) {
                    $already++;
                } elseif (is_array($metadata) && !empty($metadata['f03_snapshot_sha256'])) {
                    $modern++;
                } else {
                    $findings[] = ['gp_id' => (string) $gp->id, 'reason' => 'UNTRACKED_EXISTING_LINE_SNAPSHOT'];
                }
                continue;
            }
            if ($evidence) {
                $findings[] = ['gp_id' => (string) $gp->id, 'reason' => 'RECOVERY_EVIDENCE_WITHOUT_LINES'];
                continue;
            }

            try {
                $candidates[] = $this->prepareOne($gp, $metadata, $lock);
            } catch (Throwable $error) {
                $findings[] = ['gp_id' => (string) $gp->id, 'reason' => $error->getMessage()];
            }
        }

        $canonical = array_map(static fn (array $c): array => [
            'gp_id' => $c['gp_id'], 'source_key' => $c['source_key'],
            'source_fingerprint' => $c['source_fingerprint'],
            'original_metadata_sha256' => $c['original_metadata_sha256'],
            'snapshot_sha256' => $c['snapshot_sha256'],
            'line_count' => count($c['lines']),
            'total_debit' => $c['total_debit'],
            'business_date' => $c['business_date'],
            'journal_date' => $c['journal_date'],
        ], $candidates);
        $digest = hash('sha256', json_encode([
            'contract' => 'ERP-FIX-FINANCE-F03-HF01', 'company_code' => $company,
            'candidates' => $canonical, 'findings' => $findings,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return [
            'company_code' => $company,
            'native_gp_seen' => $posts->count(),
            'candidate_count' => count($candidates),
            'already_recovered_count' => $already,
            'modern_f03_count' => $modern,
            'candidates' => $candidates,
            'findings' => $findings,
            'plan_sha256' => $digest,
            'all_candidates_valid' => $findings === [],
        ];
    }

    /** All-or-nothing. Caller must supply the exact SHA of a reviewed dry-run. */
    public function apply(string $company, int $expectedCount, string $expectedPlanSha): array
    {
        if ($expectedCount < 1 || $expectedCount > self::MAX_DOCS
            || !preg_match('/^[a-f0-9]{64}$/D', $expectedPlanSha)) {
            throw new InvalidArgumentException('Jumlah atau SHA preflight tidak valid.');
        }
        return DB::transaction(function () use ($company, $expectedCount, $expectedPlanSha): array {
            $plan = $this->plan($company, true);
            if (!$plan['all_candidates_valid'] || $plan['candidate_count'] !== $expectedCount
                || !hash_equals($expectedPlanSha, $plan['plan_sha256'])) {
                throw new LogicException('SAFE_STOP: data/snapshot CoA berubah, jumlah tidak cocok, atau terdapat temuan. Jalankan PREVIEW ulang.');
            }

            $now = now();
            foreach ($plan['candidates'] as $candidate) {
                $rows = [];
                foreach ($candidate['lines'] as $line) {
                    $rows[] = $line + [
                        'id' => (string) Str::ulid(),
                        'general_posting_id' => $candidate['gp_id'],
                        'posting_version' => 0,
                        'source_key' => $candidate['source_key'],
                        'source_identity' => $candidate['source_identity'],
                        'source_fingerprint' => $candidate['source_fingerprint'],
                        'snapshot_sha256' => $candidate['snapshot_sha256'],
                        'line_sha256' => FinanceF03V11GpDraftSnapshotService::lineHash($line),
                        'business_date' => $candidate['business_date'],
                        'journal_date' => $candidate['journal_date'],
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                DB::table(FinanceF03V11GpDraftSnapshotService::TABLE)->insert($rows);
                DB::table(self::EVIDENCE_TABLE)->insert([
                    'id' => (string) Str::ulid(),
                    'general_posting_id' => $candidate['gp_id'],
                    'company_code' => $plan['company_code'],
                    'line_count' => count($rows),
                    'snapshot_sha256' => $candidate['snapshot_sha256'],
                    'original_metadata_sha256' => $candidate['original_metadata_sha256'],
                    'original_source_fingerprint' => $candidate['source_fingerprint'],
                    'recovery_plan_sha256' => $expectedPlanSha,
                    'recovery_basis' => 'PRE_F03_METADATA_WITH_CURRENT_COA',
                    'recovered_at' => $now,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            return [
                'company_code' => $plan['company_code'],
                'recovered_gp_count' => count($plan['candidates']),
                'recovered_line_count' => array_sum(array_map(static fn ($c) => count($c['lines']), $plan['candidates'])),
                'plan_sha256' => $expectedPlanSha,
                'gp_headers_updated' => 0, 'legacy_journal_writes' => 0,
                'pt_journal_writes' => 0, 'gl_posted' => false,
            ];
        }, 3);
    }

    private function prepareOne(object $gp, mixed $metadata, bool $lock): array
    {
        $company = strtoupper((string) $gp->company_code);
        if ($gp->status !== 'DRAFT' || (int) $gp->posting_version !== 0
            || (string) $gp->created_at >= self::PRE_F03_CUTOFF) {
            throw new LogicException('ONLY_PRE_F03_UNPOSTED_DRAFTS_ALLOWED');
        }
        if (!is_array($metadata) || ($metadata['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT'
            || !empty($metadata['f03_snapshot_sha256'])
            || ($metadata['v11_native'] ?? '') !== 'HF03A_DRAFT_ONLY'
            || !preg_match('/^ERP_RA_I20[B-D]:[A-Z_]+:/', (string) ($metadata['source_identity'] ?? ''))) {
            throw new LogicException('NOT_ORIGINAL_PRE_F03_I20_NATIVE_METADATA');
        }
        if (strlen((string) $gp->source_fingerprint) !== 64
            || !ctype_xdigit((string) $gp->source_fingerprint)) {
            throw new LogicException('INVALID_ORIGINAL_SOURCE_FINGERPRINT');
        }
        foreach (['finance_general_posting_journals', 'finance_pt_general_posting_links'] as $table) {
            if (DB::table($table)->where('general_posting_id', $gp->id)->exists()) {
                throw new LogicException('GP_HAS_JOURNAL_HISTORY_LINK');
            }
        }
        $inputLines = $metadata['snapshot_lines'] ?? null;
        if (!is_array($inputLines) || count($inputLines) < 2 || count($inputLines) > 100) {
            throw new LogicException('INVALID_PRE_F03_METADATA_LINES');
        }

        $ids = [];
        foreach ($inputLines as $line) {
            if (!is_array($line) || array_key_exists('account_id', $line)
                || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', (string) ($line['v11_coa_id'] ?? ''))) {
                throw new LogicException('INVALID_V11_ACCOUNT_IN_METADATA');
            }
            $ids[] = strtoupper((string) $line['v11_coa_id']);
        }
        $accountsQuery = DB::table('finance_v11_company_coas')
            ->where('company_code', $company)->whereIn('id', array_values(array_unique($ids)))
            ->where('is_active', true)->where('is_postable', true)->where('is_header', false)
            ->orderBy('id');
        if ($lock) $accountsQuery->lockForUpdate();
        $accounts = $accountsQuery->get(['id','company_code','code','name','account_type','normal_balance'])
            ->keyBy(fn ($row) => strtoupper((string) $row->id));

        $lines = [];
        $debitCents = 0;
        $creditCents = 0;
        foreach (array_values($inputLines) as $index => $input) {
            $account = $accounts->get(strtoupper((string) $input['v11_coa_id']));
            if (!$account || trim((string) $account->code) === '' || trim((string) $account->name) === ''
                || !in_array((string) $account->normal_balance, ['DEBIT','CREDIT'], true)) {
                throw new LogicException('MISSING_INACTIVE_OR_CROSS_PT_V11_COA');
            }
            $debit = self::cents($input['debit'] ?? null);
            $credit = self::cents($input['credit'] ?? null);
            if (($debit === 0 && $credit === 0) || ($debit !== 0 && $credit !== 0)) {
                throw new LogicException('INVALID_LINE_DEBIT_OR_CREDIT_SIDE');
            }
            $debitCents += $debit;
            $creditCents += $credit;
            $lines[] = [
                'line_no' => $index + 1,
                'company_code' => $company,
                'company_coa_id' => (string) $account->id,
                'account_code' => (string) $account->code,
                'account_name' => (string) $account->name,
                'account_type' => (string) $account->account_type,
                'normal_balance' => (string) $account->normal_balance,
                'debit' => PtJournalDraftPlanner::centsToDecimal($debit),
                'credit' => PtJournalDraftPlanner::centsToDecimal($credit),
                'description' => trim((string) ($input['description'] ?? '')),
            ];
        }
        if ($debitCents <= 0 || $debitCents !== $creditCents
            || PtJournalDraftPlanner::centsToDecimal($debitCents) !== (string) $gp->amount) {
            throw new LogicException('DEBIT_CREDIT_OR_GP_AMOUNT_MISMATCH');
        }

        return [
            'gp_id' => (string) $gp->id, 'source_key' => (string) $gp->source_key,
            'source_identity' => (string) $metadata['source_identity'],
            'source_fingerprint' => (string) $gp->source_fingerprint,
            'original_metadata_sha256' => hash('sha256', (string) $gp->metadata),
            'snapshot_sha256' => hash('sha256', json_encode([
                'company_code' => $company, 'lines' => $lines,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'business_date' => (string) $gp->business_date,
            'journal_date' => (string) $gp->journal_date,
            'total_debit' => PtJournalDraftPlanner::centsToDecimal($debitCents),
            'lines' => $lines,
        ];
    }

    private static function cents(mixed $value): int
    {
        if (is_float($value)) {
            if (!is_finite($value) || $value < 0 || $value > 999999999999) {
                throw new LogicException('UNSAFE_FLOAT_IN_OLD_METADATA');
            }
            $formatted = number_format($value, 2, '.', '');
            if (abs($value - (float) $formatted) > 0.000001) {
                throw new LogicException('OLD_METADATA_AMOUNT_HAS_MORE_THAN_TWO_DECIMALS');
            }
            $value = $formatted;
        }
        if (!is_string($value) && !is_int($value)) {
            throw new LogicException('INVALID_METADATA_AMOUNT_TYPE');
        }
        $plain = trim((string) $value);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $plain)) {
            throw new LogicException('INVALID_METADATA_AMOUNT_PRECISION');
        }
        [$whole, $fraction] = array_pad(explode('.', $plain, 2), 2, '');
        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0', STR_PAD_RIGHT);
    }

    private function assertSchema(): void
    {
        foreach (['finance_general_postings', 'finance_general_posting_journals',
            'finance_pt_general_posting_links', 'finance_v11_company_coas',
            FinanceF03V11GpDraftSnapshotService::TABLE, self::EVIDENCE_TABLE] as $table) {
            if (!Schema::hasTable($table)) {
                throw new LogicException("F03-HF01 migration/source missing: {$table}.");
            }
        }
    }
}
