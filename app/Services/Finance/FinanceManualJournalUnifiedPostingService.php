<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class FinanceManualJournalUnifiedPostingService
{
    public function __construct(
        private readonly FinanceGeneralPostingService $generalPosting,
    ) {}

    /** Legacy draft POST is permanently fail-closed; history reversal stays below. */
    public function postDraft(string $journalId, ?string $userId): array
    {
        // Kept for existing call signatures only; no legacy direct GL writes.
        throw new InvalidArgumentException('F12-C: POST Manual Journal legacy tidak diizinkan; gunakan GP CoA V11 DRAFT.');
    }

    /**
     * Reversal of any historical Manual Journal is delegated to General Posting.
     * Legacy POSTED manual journals are adopted first; no duplicate GL is created.
     */
    public function reversePosted(string $journalId, string $reason, ?string $userId): array
    {
        return DB::transaction(function () use ($journalId, $reason, $userId): array {
            $journal = DB::table('finance_journal_entries')->where('id', $journalId)->lockForUpdate()->first();
            if (! $journal) {
                throw new InvalidArgumentException('Manual Journal tidak ditemukan.');
            }
            if ((string) $journal->status === 'REVERSED' && $journal->reversal_journal_id) {
                return [
                    'general_posting_id' => null,
                    'reversal_journal_id' => (string) $journal->reversal_journal_id,
                    'idempotent' => true,
                ];
            }
            if ((string) $journal->status !== 'POSTED') {
                throw new InvalidArgumentException('Hanya Manual Journal POSTED yang dapat direversal.');
            }

            $general = $this->generalPosting->generalPostingByJournal($journalId);
            $generalId = $general
                ? (string) $general->id
                : (string) $this->generalPosting->adoptExistingJournal($journalId, $userId)['general_posting_id'];

            $this->generalPosting->reopen($generalId, $reason, $userId);

            $link = DB::table('finance_general_posting_journals')
                ->where('general_posting_id', $generalId)
                ->where('journal_entry_id', $journalId)
                ->first();

            if (! $link || ! $link->reversal_journal_id) {
                throw new InvalidArgumentException('Reversal General Posting Manual Journal tidak ditemukan.');
            }

            return [
                'general_posting_id' => $generalId,
                'reversal_journal_id' => (string) $link->reversal_journal_id,
                'reversal_journal_no' => $link->reversal_journal_no ? (string) $link->reversal_journal_no : null,
                'idempotent' => false,
            ];
        }, 3);
    }
}
