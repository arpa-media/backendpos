<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * F03: freezes PT CoA and debit/credit per GP DRAFT line.
 * This service NEVER creates a finance_pt_journal_entry, POST, or reversal.
 */
final class FinanceF03V11GpDraftSnapshotService
{
    public const TABLE = 'finance_f03_gp_v11_draft_lines';

    /**
     * Must be invoked inside the transaction that creates the owning GP.
     * CoA rows are locked so concurrent CoA edits cannot alter a half-frozen draft.
     */
    public function prepare(string $company, array $normalizedLines): array
    {
        $this->assertTransactionAndSchema();
        if (!in_array($company, ['BKJB', 'MDMF'], true)
            || count($normalizedLines) < 2 || count($normalizedLines) > 100) {
            throw new InvalidArgumentException('F03: hanya PT BKJB/MDMF dan 2–100 baris GP V11.');
        }

        $ids = [];
        foreach ($normalizedLines as $line) {
            if (!is_array($line) || isset($line['account_id'])) {
                throw new InvalidArgumentException('F03: hanya ID akun CoA V11, bukan legacy.');
            }
            $id = strtoupper(trim((string) ($line['v11_coa_id'] ?? '')));
            if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $id)) {
                throw new InvalidArgumentException('F03: ID akun V11 tidak valid.');
            }
            $ids[] = $id;
        }
        $accounts = DB::table('finance_v11_company_coas')
            ->where('company_code', $company)->whereIn('id', array_values(array_unique($ids)))
            ->where('is_active', true)->where('is_postable', true)->where('is_header', false)
            ->orderBy('id')->lockForUpdate()
            ->get(['id', 'company_code', 'code', 'name', 'account_type', 'normal_balance'])
            ->keyBy(fn ($row) => strtoupper((string) $row->id));

        $result = [];
        $debitCents = 0;
        $creditCents = 0;
        foreach (array_values($normalizedLines) as $index => $line) {
            $id = strtoupper(trim((string) $line['v11_coa_id']));
            $account = $accounts->get($id);
            if (!$account || !in_array((string) $account->normal_balance, ['DEBIT', 'CREDIT'], true)
                || trim((string) $account->code) === '' || trim((string) $account->name) === '') {
                throw new InvalidArgumentException('F03: akun V11 tidak aktif/postable, saldo normal kosong, atau salah PT.');
            }
            $debit = self::normalizedAmount($line['debit'] ?? null);
            $credit = self::normalizedAmount($line['credit'] ?? null);
            if (($debit === 0 && $credit === 0) || ($debit !== 0 && $credit !== 0)) {
                throw new InvalidArgumentException('F03: setiap baris harus debit ATAU kredit.');
            }
            $debitCents += $debit;
            $creditCents += $credit;
            $result[] = [
                'line_no' => $index + 1,
                'company_code' => $company,
                'company_coa_id' => (string) $account->id,
                'account_code' => (string) $account->code,
                'account_name' => (string) $account->name,
                'account_type' => (string) $account->account_type,
                'normal_balance' => (string) $account->normal_balance,
                'debit' => PtJournalDraftPlanner::centsToDecimal($debit),
                'credit' => PtJournalDraftPlanner::centsToDecimal($credit),
                'description' => trim((string) ($line['description'] ?? '')),
            ];
        }
        if ($debitCents <= 0 || $debitCents !== $creditCents) {
            throw new InvalidArgumentException('F03: debit dan kredit tidak seimbang sampai sen.');
        }
        $snapshot = ['company_code' => $company, 'lines' => $result];
        return [
            'company_code' => $company, 'lines' => $result,
            'total_debit' => PtJournalDraftPlanner::centsToDecimal($debitCents),
            'total_credit' => PtJournalDraftPlanner::centsToDecimal($creditCents),
            'snapshot_sha256' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        ];
    }

    /** Inserts frozen lines in the SAME DB transaction as GP header/fingerprint. */
    public function record(string $gpId, string $sourceKey, string $identity, string $fingerprint, array $prepared): void
    {
        $this->assertTransactionAndSchema();
        $gp = DB::table('finance_general_postings')->where('id', $gpId)->lockForUpdate()->first();
        if (!$gp || $gp->status !== 'DRAFT' || (int) $gp->posting_version !== 0
            || (string) $gp->company_code !== $prepared['company_code']
            || (string) $gp->source_key !== $sourceKey
            || !hash_equals((string) $gp->source_fingerprint, $fingerprint)) {
            throw new LogicException('F03: status, PT atau fingerprint GP berubah sebelum snapshot disimpan.');
        }
        $meta = json_decode((string) $gp->metadata, true);
        if (!is_array($meta) || ($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT'
            || ($meta['source_identity'] ?? '') !== $identity
            || ($meta['f03_snapshot_sha256'] ?? '') !== $prepared['snapshot_sha256']) {
            throw new LogicException('F03: metadata sumber/snapshot GP berbeda.');
        }
        if (DB::table(self::TABLE)->where('general_posting_id', $gpId)->exists()) {
            throw new LogicException('F03: snapshot GP sudah ada; dilarang overwrite.');
        }
        $now = now();
        $rows = [];
        foreach ($prepared['lines'] as $line) {
            $rows[] = $line + [
                'id' => (string) Str::ulid(),
                'general_posting_id' => $gpId,
                'posting_version' => 0,
                'source_key' => $sourceKey,
                'source_identity' => $identity,
                'source_fingerprint' => $fingerprint,
                'snapshot_sha256' => $prepared['snapshot_sha256'],
                'line_sha256' => self::lineHash($line),
                'business_date' => $gp->business_date,
                'journal_date' => $gp->journal_date,
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        DB::table(self::TABLE)->insert($rows);
    }

    /** A repeat request is idempotent only when all source and frozen-line evidence matches. */
    public function isExactReplay(object $gp, string $sourceKey, string $identity, array $prepared): bool
    {
        $this->assertTransactionAndSchema();
        $meta = json_decode((string) $gp->metadata, true);
        if (!is_array($meta) || $gp->status !== 'DRAFT' || (int) $gp->posting_version !== 0
            || ($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT'
            || ($meta['source_identity'] ?? '') !== $identity
            || ($meta['f03_snapshot_sha256'] ?? '') !== $prepared['snapshot_sha256']
            || (string) $gp->company_code !== $prepared['company_code']
            || (string) $gp->source_key !== $sourceKey) {
            return false;
        }
        $rows = DB::table(self::TABLE)->where('general_posting_id', $gp->id)
            ->orderBy('line_no')->lockForUpdate()->get();
        if ($rows->count() !== count($prepared['lines'])) return false;
        foreach ($prepared['lines'] as $index => $line) {
            $row = $rows[$index];
            if ((int) $row->posting_version !== 0
                || (string) $row->company_code !== $prepared['company_code']
                || (string) $row->source_key !== $sourceKey
                || (string) $row->source_identity !== $identity
                || !hash_equals((string) $row->source_fingerprint, (string) $gp->source_fingerprint)
                || !hash_equals((string) $row->snapshot_sha256, $prepared['snapshot_sha256'])
                || !hash_equals((string) $row->line_sha256, self::lineHash($line))) {
                return false;
            }
        }
        return true;
    }

    public static function lineHash(array $line): string
    {
        return hash('sha256', json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function normalizedAmount(mixed $value): int
    {
        // The native validator has checked these ORIGINAL source decimals.
        // Never round or cast journal amounts via float before freezing them.
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('F03: nominal wajib angka desimal sumber.');
        }
        $plain = trim((string) $value);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $plain)) {
            throw new InvalidArgumentException('F03: nominal melebihi presisi dua desimal.');
        }
        [$whole, $fraction] = array_pad(explode('.', $plain, 2), 2, '');
        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0', STR_PAD_RIGHT);
    }

    private function assertTransactionAndSchema(): void
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('F03: snapshot hanya boleh ditulis dalam transaksi GP.');
        }
        if (!Schema::hasTable(self::TABLE)) {
            throw new LogicException('F03: migration snapshot belum dijalankan; GP V11 ditolak aman.');
        }
    }
}
