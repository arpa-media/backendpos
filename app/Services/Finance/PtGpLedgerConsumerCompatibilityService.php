<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Operator-only comparison. Does NOT feed GP, GL, reporting, or another writer. */
final class PtGpLedgerConsumerCompatibilityService
{
    public function inspect(string $company, string $postingId): array
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
            throw new InvalidArgumentException('PT harus BKJB, MDMF, atau APB.');
        }
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $postingId)) {
            throw new InvalidArgumentException('Gunakan ID GP ULID asli.');
        }
        $gp = DB::table('finance_general_postings')->where('company_code', $company)
            ->where('id', $postingId)->first(['id', 'company_code', 'posting_no', 'status', 'posting_version', 'source_key']);
        if (!$gp) throw new InvalidArgumentException('GP tidak ditemukan untuk PT terpilih.');

        $issues = [];
        $oldRows = DB::table('finance_general_posting_journals')
            ->where('general_posting_id', $postingId)->orderByDesc('posting_version')->limit(3)
            ->get(['posting_version', 'journal_entry_id', 'journal_no']);
        $legacy = [];
        foreach ($oldRows as $link) {
            $entry = DB::table('finance_journal_entries')->where('id', $link->journal_entry_id)
                ->where('company_code', $company)->first(['status', 'total_debit', 'total_credit']);
            if (!$entry) $issues[] = 'LEGACY_JOURNAL_WRONG_PT_OR_MISSING';
            $legacy[] = [
                'posting_version' => (int) $link->posting_version,
                'journal_entry_id' => (string) $link->journal_entry_id,
                'journal_no' => (string) $link->journal_no,
                'journal_pt_verified' => $entry !== null,
                'journal_status' => $entry?->status,
                'total_debit' => $entry?->total_debit,
                'total_credit' => $entry?->total_credit,
            ];
        }

        $ptTableExists = Schema::hasTable('finance_pt_general_posting_links');
        $newRows = $ptTableExists ? DB::table('finance_pt_general_posting_links')
            ->where('company_code', $company)->where('general_posting_id', $postingId)
            ->orderByDesc('posting_version')->limit(3)
            ->get(['posting_version', 'journal_entry_id', 'source_key', 'source_snapshot_sha256']) : collect();
        $ptJournals = [];
        foreach ($newRows as $link) {
            $entry = DB::table('finance_pt_journal_entries')->where('company_code', $company)
                ->where('id', $link->journal_entry_id)
                ->first(['id', 'journal_no', 'status', 'source_key', 'total_debit', 'total_credit']);
            if (!$entry) $issues[] = 'PT_JOURNAL_WRONG_PT_OR_MISSING';
            if ($entry && (string) $entry->source_key !== (string) $link->source_key) {
                $issues[] = 'PT_LINK_JOURNAL_SOURCE_KEY_MISMATCH';
            }
            $expectedSourceKey = 'GENERAL:'.(string) $gp->source_key.':V'.(int) $link->posting_version;
            if ((string) $link->source_key !== $expectedSourceKey) {
                $issues[] = 'PT_LINK_GP_SOURCE_KEY_MISMATCH';
            }
            $lineCount = 0;
            $lineTotalsMatch = false;
            if ($entry) {
                $lines = DB::table('finance_pt_journal_lines')->where('company_code', $company)
                    ->where('journal_entry_id', $entry->id)->orderBy('line_no')
                    ->limit(101)->get(['debit', 'credit']);
                $lineCount = $lines->count();
                if ($lineCount >= 2 && $lineCount <= 100) {
                    $debitCents = 0;
                    $creditCents = 0;
                    foreach ($lines as $line) {
                        $debitCents += PtJournalDraftPlanner::decimalToCents((string) $line->debit);
                        $creditCents += PtJournalDraftPlanner::decimalToCents((string) $line->credit);
                    }
                    $lineTotalsMatch = $debitCents === PtJournalDraftPlanner::decimalToCents((string) $entry->total_debit)
                        && $creditCents === PtJournalDraftPlanner::decimalToCents((string) $entry->total_credit)
                        && $debitCents > 0 && $debitCents === $creditCents;
                }
                if (!$lineTotalsMatch) $issues[] = 'PT_JOURNAL_LINE_TOTAL_OR_BALANCE_MISMATCH';
            }
            $ptJournals[] = [
                'posting_version' => (int) $link->posting_version,
                'journal_entry_id' => (string) $link->journal_entry_id,
                'journal_no' => $entry?->journal_no,
                'journal_pt_verified' => $entry !== null,
                'journal_status' => $entry?->status,
                'total_debit' => $entry?->total_debit,
                'total_credit' => $entry?->total_credit,
                'line_count' => $lineCount,
                'line_totals_match' => $lineTotalsMatch,
                'snapshot_present' => strlen((string) $link->source_snapshot_sha256) === 64,
            ];
        }

        if (!$ptTableExists) $issues[] = 'P05_PT_LINK_TABLE_PENDING';
        if (count($legacy) > 0 && count($ptJournals) > 0) {
            $issues[] = 'DUAL_LEDGER_LINK_FOR_SAME_GP_BLOCKER';
        }
        if (count($ptJournals) > 0) {
            $issues[] = 'PT_LEDGER_LINK_PRESENT_WHILE_PRODUCTION_WRITER_NOT_ARMED';
        }
        if (count($legacy) === 3 || count($ptJournals) === 3) {
            $issues[] = 'LINK_HISTORY_TRUNCATED_MANUAL_REVIEW';
        }
        if ((string) $gp->status === 'POSTED' && count($legacy) === 0 && count($ptJournals) === 0) {
            $issues[] = 'POSTED_GP_WITHOUT_JOURNAL_LINK';
        }
        if ($legacy !== [] && $ptJournals === []) {
            $source = 'LEGACY_ONLY';
        } elseif ($legacy === [] && $ptJournals === []) {
            $source = 'NO_LINK';
        } elseif ($legacy === []) {
            $source = 'PT_ONLY_UNEXPECTED_WHILE_LOCKED';
        } else {
            $source = 'DUAL_LINK_CONFLICT';
        }

        return [
            'contract' => 'ERP-COA-UNIFIED-PT-I04-P06',
            'mode' => 'CLI_READ_ONLY_SINGLE_GP_NO_HTTP',
            'status' => $issues === [] ? 'GP_LEDGER_SOURCE_CLASSIFIED_WRITER_LOCKED' : 'GP_LEDGER_COMPATIBILITY_REVIEW_REQUIRED',
            'company_code' => $company,
            'general_posting_id' => (string) $gp->id,
            'posting_no' => (string) $gp->posting_no,
            'posting_status' => (string) $gp->status,
            'posting_version' => (int) $gp->posting_version,
            'source_classification' => $source,
            'legacy_journal_links' => $legacy,
            'pt_journal_links' => $ptJournals,
            'pt_link_table_present' => $ptTableExists,
            'issues' => array_values(array_unique($issues)),
            'apb_isolation' => true,
            'combined_header_preview' => 'BKJB_MDMF_READ_ONLY_NOT_IN_THIS_CLI',
            'active_gl_consumer' => 'LEGACY_UNCHANGED',
            'writer_switch_enabled' => false,
            'database_writes' => 0,
            'gl_writes' => 0,
        ];
    }
}
