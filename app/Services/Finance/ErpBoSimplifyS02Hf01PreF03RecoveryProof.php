<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * S02-HF01: only recognizes the EXACT pre-F03 recovery evidence already
 * produced by FinanceF03Hf01LegacyDraftRecoveryService.
 *
 * Does not synthesize a fingerprint, change the GP or frozen lines, issue
 * a GL journal, grant permissions, or unlock the production writer.
 * The original F03 writer still re-validates source, CoA, amounts and
 * periods inside the POST/UNPOST transaction.
 */
final class ErpBoSimplifyS02Hf01PreF03RecoveryProof
{
    private const CUTOFF = '2026-11-29 00:00:00';

    public function valid(object $gp, array $meta): bool
    {
        try {
            // Only the explicit local I20 dummy lane may accept this recovery.
            $lane = app(FinanceF15ALocalGpWriterService::class)->laneStatus();
            if (($lane['enabled'] ?? false) !== true
                || ($lane['i20_dummy_enabled'] ?? false) !== true
                || ($lane['production_writer_switched'] ?? true) !== false
                || !in_array((string) $gp->company_code, ['BKJB', 'MDMF'], true)
                || (string) $gp->created_at >= self::CUTOFF
                || ($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT'
                || ($meta['v11_native'] ?? '') !== 'HF03A_DRAFT_ONLY'
                || !empty($meta['manual_correction'])
                || !empty($meta['f03_snapshot_sha256'])
                || !preg_match('/^ERP_RA_I20[B-D]:[A-Z_]+:[0-9A-HJKMNP-TV-Z]{26}$/D',
                    (string) ($meta['source_identity'] ?? ''))
                || !preg_match('/^[a-f0-9]{64}$/iD', (string) $gp->source_fingerprint)) {
                return false;
            }
            foreach ([FinanceF03Hf01LegacyDraftRecoveryService::EVIDENCE_TABLE,
                FinanceF03V11GpDraftSnapshotService::TABLE] as $table) {
                if (!Schema::hasTable($table)) return false;
            }
            $proof = DB::table(FinanceF03Hf01LegacyDraftRecoveryService::EVIDENCE_TABLE)
                ->where('general_posting_id', $gp->id)
                ->where('company_code', $gp->company_code)->first();
            if (!$proof
                || (string) $proof->recovery_basis !== 'PRE_F03_METADATA_WITH_CURRENT_COA'
                || !hash_equals((string) $proof->original_metadata_sha256,
                    hash('sha256', (string) $gp->metadata))
                || !hash_equals((string) $proof->original_source_fingerprint,
                    (string) $gp->source_fingerprint)
                || !preg_match('/^[a-f0-9]{64}$/iD', (string) $proof->snapshot_sha256)
                || (int) $proof->line_count < 2
                || (int) $proof->line_count > 100) {
                return false;
            }
            $rows = DB::table(FinanceF03V11GpDraftSnapshotService::TABLE)
                ->where('general_posting_id', $gp->id)
                ->orderBy('line_no')->limit(101)->get();
            if ($rows->count() !== (int) $proof->line_count) return false;

            $lines = [];
            $debit = 0;
            $credit = 0;
            foreach ($rows as $index => $row) {
                $line = [
                    'line_no' => $index + 1,
                    'company_code' => (string) $row->company_code,
                    'company_coa_id' => (string) $row->company_coa_id,
                    'account_code' => (string) $row->account_code,
                    'account_name' => (string) $row->account_name,
                    'account_type' => (string) $row->account_type,
                    'normal_balance' => (string) $row->normal_balance,
                    'debit' => (string) $row->debit,
                    'credit' => (string) $row->credit,
                    'description' => (string) ($row->description ?? ''),
                ];
                if ((int) $row->line_no !== $index + 1
                    || (int) $row->posting_version !== 0
                    || (string) $row->company_code !== (string) $gp->company_code
                    || (string) $row->source_key !== (string) $gp->source_key
                    || (string) $row->source_identity !== (string) $meta['source_identity']
                    || (string) $row->source_fingerprint !== (string) $gp->source_fingerprint
                    || (string) $row->business_date !== (string) $gp->business_date
                    || (string) $row->journal_date !== (string) $gp->journal_date
                    || !hash_equals((string) $proof->snapshot_sha256, (string) $row->snapshot_sha256)
                    || !hash_equals((string) $row->line_sha256,
                        FinanceF03V11GpDraftSnapshotService::lineHash($line))) {
                    return false;
                }
                $d = PtJournalDraftPlanner::decimalToCents($line['debit']);
                $c = PtJournalDraftPlanner::decimalToCents($line['credit']);
                if (($d === 0 && $c === 0) || ($d > 0 && $c > 0)) return false;
                $debit += $d;
                $credit += $c;
                $lines[] = $line;
            }
            $frozenSha = hash('sha256', json_encode([
                'company_code' => (string) $gp->company_code, 'lines' => $lines,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return $debit > 0 && $debit === $credit
                && PtJournalDraftPlanner::centsToDecimal($debit) === (string) $gp->amount
                && hash_equals((string) $proof->snapshot_sha256, $frozenSha);
        } catch (Throwable $error) {
            // Fail closed; incomplete recovery must never bypass native F03.
            return false;
        }
    }
}
