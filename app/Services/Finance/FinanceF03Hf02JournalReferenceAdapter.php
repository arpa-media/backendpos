<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;

/**
 * Typed GP -> journal identity adapter, intentionally READ-ONLY.
 * A PT journal ULID must never be interpreted as a legacy-journal FK.
 * Historical legacy and PT versions can coexist on DIFFERENT versions;
 * a given GP/version must have exactly one ledger identity.
 */
final class FinanceF03Hf02JournalReferenceAdapter
{
    public const LEGACY = 'LEGACY_JOURNAL';
    public const PT = 'PT_V11_JOURNAL';

    private const REQUIRED = [
        'finance_general_postings', 'finance_general_posting_journals',
        'finance_journal_entries', 'finance_pt_general_posting_links',
        'finance_pt_journal_entries', 'finance_pt_journal_lines',
    ];

    public function inspect(string $company, string $generalPostingId): array
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)
            || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $generalPostingId)) {
            throw new InvalidArgumentException('Perusahaan atau ULID General Posting tidak valid.');
        }
        foreach (self::REQUIRED as $table) {
            if (!Schema::hasTable($table)) {
                throw new LogicException("F03-HF02 prerequisite table {$table} tidak tersedia.");
            }
        }
        $gp = DB::table('finance_general_postings')
            ->where('company_code', $company)->where('id', $generalPostingId)
            ->first(['id','posting_no','company_code','status','posting_version','source_key']);
        if (!$gp) throw new InvalidArgumentException('GP tidak ditemukan pada PT yang dipilih.');

        $refs = [];
        $issues = [];
        $legacy = DB::table('finance_general_posting_journals')
            ->where('general_posting_id', $generalPostingId)
            ->orderBy('posting_version')->limit(101)
            ->get(['posting_version','journal_entry_id','journal_no','reversal_journal_id']);
        if ($legacy->count() > 100) $issues[] = 'LEGACY_HISTORY_OVER_100_REQUIRE_BOUNDED_REVIEW';
        foreach ($legacy->take(100) as $link) {
            $entry = DB::table('finance_journal_entries')
                ->where('id', $link->journal_entry_id)
                ->where('company_code', $company)
                ->first(['id','status','source_key','total_debit','total_credit']);
            $version = (int) $link->posting_version;
            $valid = $entry !== null && $version >= 1 && $version <= (int) $gp->posting_version;
            if (!$entry || $version < 1 || $version > (int) $gp->posting_version) {
                $issues[] = 'LEGACY_REFERENCE_MISSING_CROSS_PT_OR_INVALID_VERSION';
            }
            if ($entry && (string) $entry->source_key !== self::journalSourceKey($gp->source_key, $version)) {
                $issues[] = 'LEGACY_SOURCE_KEY_MISMATCH';
                $valid = false;
            }
            if ($entry && !self::totalsBalanced((string) $entry->total_debit, (string) $entry->total_credit)) {
                $issues[] = 'LEGACY_JOURNAL_NOT_BALANCED';
                $valid = false;
            }
            $refs[] = [
                'ledger_system' => self::LEGACY,
                'posting_version' => $version,
                'journal_entry_id' => (string) $link->journal_entry_id,
                'journal_no' => (string) $link->journal_no,
                'journal_status' => $entry?->status,
                'reversal_journal_id' => $link->reversal_journal_id ? (string) $link->reversal_journal_id : null,
                'company_verified' => $entry !== null,
                'safe_for_legacy_fk' => $valid,
                'safe_for_pt_fk' => false,
            ];
        }

        $pt = DB::table('finance_pt_general_posting_links')
            ->where('general_posting_id', $generalPostingId)->where('company_code', $company)
            ->orderBy('posting_version')->limit(101)
            ->get(['posting_version','journal_entry_id','source_key','source_snapshot_sha256']);
        if ($pt->count() > 100) $issues[] = 'PT_HISTORY_OVER_100_REQUIRE_BOUNDED_REVIEW';
        foreach ($pt->take(100) as $link) {
            $version = (int) $link->posting_version;
            $entry = DB::table('finance_pt_journal_entries')
                ->where('company_code', $company)->where('id', $link->journal_entry_id)
                ->first(['id','journal_no','status','source_key','snapshot_sha256','total_debit','total_credit']);
            $valid = $entry !== null && $version >= 1 && $version <= (int) $gp->posting_version;
            if (!$entry || $version < 1 || $version > (int) $gp->posting_version) {
                $issues[] = 'PT_REFERENCE_MISSING_CROSS_PT_OR_INVALID_VERSION';
            }
            $expected = self::journalSourceKey($gp->source_key, $version);
            if (!$entry || (string) $entry->source_key !== (string) $link->source_key
                || (string) $link->source_key !== $expected) {
                $issues[] = 'PT_SOURCE_KEY_MISMATCH';
                $valid = false;
            }
            if (strlen((string) $link->source_snapshot_sha256) !== 64
                || !$entry || (string) $entry->snapshot_sha256 !== (string) $link->source_snapshot_sha256) {
                $issues[] = 'PT_SOURCE_SNAPSHOT_SHA_MISMATCH';
                $valid = false;
            }
            if ($entry) {
                $lines = DB::table('finance_pt_journal_lines')
                    ->where('company_code', $company)->where('journal_entry_id', $entry->id)
                    ->orderBy('line_no')->limit(101)
                    ->get(['company_code','line_no','debit','credit']);
                $debit = 0;
                $credit = 0;
                foreach ($lines as $index => $line) {
                    if ((int) $line->line_no !== $index + 1
                        || (string) $line->company_code !== $company) {
                        $issues[] = 'PT_LINE_SEQUENCE_OR_COMPANY_MISMATCH';
                    }
                    $debit += PtJournalDraftPlanner::decimalToCents((string) $line->debit);
                    $credit += PtJournalDraftPlanner::decimalToCents((string) $line->credit);
                }
                if ($lines->count() < 2 || $lines->count() > 100 || $debit <= 0
                    || $debit !== $credit
                    || PtJournalDraftPlanner::centsToDecimal($debit) !== (string) $entry->total_debit
                    || PtJournalDraftPlanner::centsToDecimal($credit) !== (string) $entry->total_credit) {
                    $issues[] = 'PT_JOURNAL_LINE_TOTAL_OR_BALANCE_MISMATCH';
                    $valid = false;
                }
            }
            $refs[] = [
                'ledger_system' => self::PT,
                'posting_version' => $version,
                'journal_entry_id' => (string) $link->journal_entry_id,
                'journal_no' => $entry ? (string) $entry->journal_no : null,
                'journal_status' => $entry?->status,
                'reversal_journal_id' => null,
                'company_verified' => $entry !== null,
                'safe_for_legacy_fk' => false,
                'safe_for_pt_fk' => $valid,
            ];
        }

        $byVersion = [];
        foreach ($refs as $ref) $byVersion[$ref['posting_version']][] = $ref;
        foreach ($byVersion as $rows) {
            if (count($rows) !== 1) $issues[] = 'DUAL_OR_DUPLICATED_LEDGER_IDENTITY_SAME_GP_VERSION';
        }
        $active = $byVersion[(int) $gp->posting_version] ?? [];
        if ((string) $gp->status === 'POSTED') {
            if (count($active) !== 1 || ($active[0]['journal_status'] ?? '') !== 'POSTED'
                || !($active[0]['company_verified'] ?? false)
                || ($active[0]['reversal_journal_id'] ?? null)) {
                $issues[] = 'POSTED_GP_WITHOUT_SINGLE_VALID_CURRENT_JOURNAL';
            }
        } elseif ((string) $gp->status === 'DRAFT' && (int) $gp->posting_version === 0 && $refs !== []) {
            $issues[] = 'ZERO_VERSION_DRAFT_HAS_LEDGER_LINK';
        }

        usort($refs, static fn ($a, $b) => $a['posting_version'] <=> $b['posting_version']);
        return [
            'company_code' => $company,
            'general_posting_id' => (string) $gp->id,
            'posting_no' => (string) $gp->posting_no,
            'posting_status' => (string) $gp->status,
            'posting_version' => (int) $gp->posting_version,
            'references' => $refs,
            'current_version_reference' => count($active) === 1 ? $active[0] : null,
            'issues' => array_values(array_unique($issues)),
            'typed_identity_contract' => 'GP_PT_VERSION_JOURNAL_SYSTEM_ID',
            'pt_id_accepted_by_legacy_fk' => false,
            'production_pt_callback_dispatch_enabled' => false,
            'database_writes' => 0,
        ];
    }

    /** Future consumers must opt into this guard; F03-HF02 changes no writer. */
    public function assertLegacyFkReference(array $reference): string
    {
        if (($reference['ledger_system'] ?? null) !== self::LEGACY
            || !($reference['safe_for_legacy_fk'] ?? false)
            || empty($reference['journal_entry_id'])) {
            throw new LogicException('PT V11 journal ID tidak dapat dimasukkan ke FK jurnal legacy.');
        }
        return (string) $reference['journal_entry_id'];
    }

    /** No PT callback can be dispatched to I11-I18 on this patch. */
    public function assertPtCallbackDispatchAllowed(): never
    {
        throw new LogicException('F03-HF02: callback PT I11-I18 belum bermigrasi dan writer V11 tetap terkunci.');
    }

    private static function journalSourceKey(mixed $sourceKey, int $version): string
    {
        return 'GENERAL:'.(string) $sourceKey.':V'.$version;
    }

    private static function totalsBalanced(string $debit, string $credit): bool
    {
        $d = PtJournalDraftPlanner::decimalToCents($debit);
        return $d > 0 && $d === PtJournalDraftPlanner::decimalToCents($credit);
    }
}
