<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Dormant, reviewable SQL adapter, never wired into FinanceGeneralPostingService.
 * There is intentionally no public SQL write method. The public entry point
 * ALWAYS rejects before resolving DB. Removing the outer gate alone is still
 * insufficient: callback/PT-FK compatibility denies the private transaction.
 */
final class PtAtomicSqlCandidateExecutor
{
    public function postToProduction(): never
    {
        (new PtSingleWriterCutoverLockedGate())->assertCanSwitchWriter();
        throw new LogicException('Writer remains disabled until separate finance cutover.');
    }

    /**
     * Not invoked by any public method. Reference design for one DB transaction:
     * no legacy dual-write, no callback dispatch with an incompatible journal ID.
     */
    private function executeAtomicCandidate(array $set, string $actorId): array
    {
        return DB::transaction(function () use ($set, $actorId): array {
            $pt = (string) $set['company_code'];
            $gpId = (string) $set['general_posting_id'];
            $expected = (int) $set['expected_current_version'];
            $fingerprint = (string) $set['source_fingerprint'];

            $gp = DB::table('finance_general_postings')->where('id', $gpId)
                ->where('company_code', $pt)->lockForUpdate()->first();
            if (!$gp || (string) $gp->status !== 'DRAFT'
                || (int) $gp->posting_version !== $expected
                || !hash_equals((string) $gp->source_fingerprint, $fingerprint)) {
                throw new LogicException('GP scope/version/source changed; abort SQL transaction.');
            }
            if (DB::table('finance_general_posting_journals')->where('general_posting_id', $gpId)->exists()
                || DB::table('finance_pt_general_posting_links')->where('company_code', $pt)
                    ->where('general_posting_id', $gpId)->exists()) {
                throw new LogicException('GP already has legacy/PT journal history.');
            }
            $key = (string) $set['journal_header']['source_key'];
            if (DB::table('finance_journal_entries')->where('company_code', $pt)->where('source_key', $key)->exists()
                || DB::table('finance_pt_journal_entries')->where('company_code', $pt)->where('source_key', $key)->exists()) {
                throw new LogicException('Journal source key collision.');
            }
            // Future authorization must verify Sanctum, Spatie, effective outlet
            // scope, company approval, source fingerprint recomputation,
            // period lock, reversal identity and all I11-I18 before/after hooks.
            // P09 proves that current hooks still use legacy journal IDs/FKs.
            // THIS GUARD IS INSIDE THE SQL TRANSACTION AND MUST NOT BE SKIPPED.
            (new PtJournalCallbackAdapterCompatibility())->assertPtCallbackDispatchAllowed();

            $stamp = now();
            $journalId = (string) Str::ulid();
            $header = $set['journal_header'] + [
                'id' => $journalId,
                'journal_no' => 'PTJ-'.strtoupper($pt).'-'.str_replace('-', '', (string) $gp->business_date)
                    .'-'.substr($journalId, -12),
                'posted_at' => $stamp,
                'posted_by_user_id' => $actorId,
                'created_by_user_id' => $actorId,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
            DB::table('finance_pt_journal_entries')->insert($header);
            foreach ($set['journal_lines'] as $line) {
                DB::table('finance_pt_journal_lines')->insert($line + [
                    'id' => (string) Str::ulid(),
                    'journal_entry_id' => $journalId,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ]);
            }
            DB::table('finance_pt_general_posting_links')->insert($set['gp_link'] + [
                'id' => (string) Str::ulid(),
                'journal_entry_id' => $journalId,
                'committed_at' => $stamp,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ]);
            $updated = DB::table('finance_general_postings')->where('id', $gpId)
                ->where('company_code', $pt)->where('status', 'DRAFT')
                ->where('posting_version', $expected)->where('source_fingerprint', $fingerprint)
                ->update([
                    'status' => 'POSTED',
                    'posting_version' => $set['next_posting_version'],
                    'posted_at' => $stamp,
                    'posted_by_user_id' => $actorId,
                    'updated_by_user_id' => $actorId,
                    'updated_at' => $stamp,
                ]);
            if ($updated !== 1) throw new LogicException('GP compare-and-swap failed; rollback all.');

            // After-hooks must be part of the SAME transaction. No legacy
            // callbacks are invoked here. Until adapters exist, reject POST.
            throw new LogicException('PT post callbacks/consumer FK not certified; rollback all.');
        }, 3);
    }
}
