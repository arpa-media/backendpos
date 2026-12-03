<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Local-only, READ-ONLY proof that GP V1 was fully reversed in the PT ledger.
 * No cleanup, reset to V0, migration or legacy journal compatibility shortcut.
 */
final class ErpBoSimplifyS02Hf05RepostEvidence
{
    public function inspect(object $gp, array $identity): array
    {
        if ((string) $gp->status !== 'DRAFT' || (int) $gp->posting_version !== 1
            || !empty($identity['issues'])
            || !empty($identity['production_pt_callback_dispatch_enabled'])) {
            throw new LogicException('Repost V2 memerlukan GP DRAFT versi 1 dan lineage PT tanpa temuan.');
        }
        $company = (string) $gp->company_code;
        $id = (string) $gp->id;
        $links = DB::table('finance_pt_general_posting_links')
            ->where('company_code', $company)->where('general_posting_id', $id)
            ->limit(3)->get(['posting_version', 'journal_entry_id', 'source_key', 'source_snapshot_sha256']);
        if ($links->count() !== 1 || (int) $links[0]->posting_version !== 1) {
            throw new LogicException('Repost V2 membutuhkan tepat satu PT GP link versi 1 dan belum ada versi 2.');
        }
        $link = $links[0];
        if ((string) $link->source_key !== 'GENERAL:'.$gp->source_key.':V1') {
            throw new LogicException('GP V1 source key berubah.');
        }
        $original = DB::table('finance_pt_journal_entries')->where('company_code', $company)
            ->where('id', $link->journal_entry_id)->first();
        if (!$original || (string) $original->status !== 'POSTED'
            || (string) $original->source_type !== 'GENERAL'
            || (string) $original->source_id !== $id
            || (string) $original->source_key !== (string) $link->source_key
            || !$original->reversal_journal_id
            || !hash_equals((string) $original->snapshot_sha256, (string) $link->source_snapshot_sha256)
            || strlen((string) $original->snapshot_sha256) !== 64) {
            throw new LogicException('Original PT V1 belum direversal atau fingerprint sumber tidak cocok.');
        }
        $reverse = DB::table('finance_pt_journal_entries')->where('company_code', $company)
            ->where('id', $original->reversal_journal_id)->first();
        if (!$reverse || (string) $reverse->status !== 'POSTED'
            || (string) $reverse->source_type !== 'GENERAL_REVERSAL'
            || (string) $reverse->source_id !== $id
            || (string) $reverse->source_key !== 'GENERAL_REV:'.$gp->source_key.':V1'
            || (string) $reverse->reversal_of_journal_id !== (string) $original->id
            || $reverse->reversal_journal_id) {
            throw new LogicException('Jurnal reversal V1 tidak valid atau tidak terhubung ke original PT.');
        }
        $v1 = DB::table('finance_pt_journal_lines')->where('company_code', $company)
            ->where('journal_entry_id', $original->id)->orderBy('line_no')->limit(101)->get();
        $rev = DB::table('finance_pt_journal_lines')->where('company_code', $company)
            ->where('journal_entry_id', $reverse->id)->orderBy('line_no')->limit(101)->get();
        if ($v1->count() < 2 || $v1->count() > 100 || $v1->count() !== $rev->count()) {
            throw new LogicException('Jumlah baris original dan reversal V1 tidak cocok.');
        }
        foreach ($v1 as $index => $line) {
            $inverse = $rev[$index];
            if ((int) $line->line_no !== $index + 1 || (int) $inverse->line_no !== $index + 1
                || (string) $line->company_coa_id !== (string) $inverse->company_coa_id
                || (string) $line->account_code !== (string) $inverse->account_code
                || PtJournalDraftPlanner::decimalToCents((string) $line->debit)
                    !== PtJournalDraftPlanner::decimalToCents((string) $inverse->credit)
                || PtJournalDraftPlanner::decimalToCents((string) $line->credit)
                    !== PtJournalDraftPlanner::decimalToCents((string) $inverse->debit)) {
                throw new LogicException('Baris reversal V1 bukan debit/kredit kebalikan yang valid.');
            }
        }
        if (PtJournalDraftPlanner::decimalToCents((string) $original->total_debit)
                !== PtJournalDraftPlanner::decimalToCents((string) $reverse->total_credit)
            || PtJournalDraftPlanner::decimalToCents((string) $original->total_credit)
                !== PtJournalDraftPlanner::decimalToCents((string) $reverse->total_debit)
            || DB::table('finance_pt_journal_entries')->where('company_code', $company)
                ->where('source_type', 'GENERAL')->where('source_id', $id)
                ->whereNull('reversal_journal_id')->exists()
            || DB::table('finance_pt_journal_entries')->where('company_code', $company)
                ->where('source_key', 'GENERAL:'.$gp->source_key.':V2')->exists()) {
            throw new LogicException('PT V1 reversal tidak seimbang atau masih ada jurnal GP yang efektif.');
        }
        return [
            'contract' => 'ERP-BO-SIMPLIFY-S02-HF05',
            'original_pt_journal_id' => (string) $original->id,
            'reversal_pt_journal_id' => (string) $reverse->id,
            'reversed_version' => 1,
            'next_version' => 2,
            'source_snapshot_sha256' => (string) $original->snapshot_sha256,
            'database_writes' => 0,
        ];
    }
}
