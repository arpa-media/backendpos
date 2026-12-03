<?php

namespace App\Services\Finance;

use InvalidArgumentException;

/**
 * Pure, deterministic, no-DB transaction blueprint for one GP/one PT.
 * This class cannot post. Its output must never be interpreted as permission
 * to bypass source callback/period/role validation in the actual writer.
 */
final class PtSingleWriterTransactionBlueprint
{
    public function build(array $gp, array $journal): array
    {
        $company = strtoupper(trim((string) ($gp['company_code'] ?? '')));
        $id = trim((string) ($gp['id'] ?? ''));
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)
            || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $id)) {
            throw new InvalidArgumentException('PT atau ID General Posting tidak valid.');
        }
        if (strtoupper((string) ($gp['status'] ?? '')) !== 'DRAFT') {
            throw new InvalidArgumentException('Hanya GP DRAFT yang dapat menjadi kandidat satu writer.');
        }
        $version = $gp['posting_version'] ?? null;
        if (!is_int($version) || $version < 0 || $version > 999999) {
            throw new InvalidArgumentException('Versi General Posting tidak valid.');
        }
        $fingerprint = (string) ($gp['source_fingerprint'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/i', $fingerprint)) {
            throw new InvalidArgumentException('Fingerprint sumber GP tidak valid.');
        }
        if (strtoupper((string) ($journal['company_code'] ?? '')) !== $company || empty($journal['balanced'])) {
            throw new InvalidArgumentException('Draft jurnal bukan milik PT yang sama atau belum seimbang.');
        }
        $sourceKey = 'GENERAL:'.(string) ($gp['source_key'] ?? '').':V'.($version + 1);
        if (strlen($sourceKey) > 191 || trim((string) ($gp['source_key'] ?? '')) === '') {
            throw new InvalidArgumentException('Source key jurnal tidak valid.');
        }
        $lines = $journal['lines'] ?? null;
        if (!is_array($lines) || count($lines) < 2 || count($lines) > 100) {
            throw new InvalidArgumentException('Draft jurnal harus memiliki 2-100 baris.');
        }
        $debit = 0;
        $credit = 0;
        $normalized = [];
        foreach (array_values($lines) as $i => $line) {
            if (!is_array($line) || strtoupper((string) ($line['company_code'] ?? '')) !== $company
                || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', (string) ($line['company_coa_id'] ?? ''))) {
                throw new InvalidArgumentException('Baris jurnal tidak memiliki kepemilikan CoA PT yang sah.');
            }
            $d = PtJournalDraftPlanner::decimalToCents((string) ($line['debit'] ?? '0'));
            $c = PtJournalDraftPlanner::decimalToCents((string) ($line['credit'] ?? '0'));
            if (($d === 0 && $c === 0) || ($d > 0 && $c > 0)) {
                throw new InvalidArgumentException('Baris jurnal harus tepat salah satu debit atau kredit.');
            }
            $debit += $d;
            $credit += $c;
            $normalized[] = [
                'line_no' => $i + 1,
                'company_code' => $company,
                'company_coa_id' => (string) $line['company_coa_id'],
                'account_code' => (string) ($line['account_code'] ?? ''),
                'account_name' => (string) ($line['account_name'] ?? ''),
                'debit' => PtJournalDraftPlanner::centsToDecimal($d),
                'credit' => PtJournalDraftPlanner::centsToDecimal($c),
            ];
        }
        if ($debit <= 0 || $debit !== $credit
            || PtJournalDraftPlanner::decimalToCents((string) ($journal['total_debit'] ?? '')) !== $debit
            || PtJournalDraftPlanner::decimalToCents((string) ($journal['total_credit'] ?? '')) !== $credit) {
            throw new InvalidArgumentException('Total debit dan kredit tidak identik secara integer cents.');
        }
        $snapshot = [
            'company_code' => $company,
            'general_posting_id' => $id,
            'posting_version' => $version + 1,
            'source_key' => $sourceKey,
            'source_fingerprint' => $fingerprint,
            'lines' => $normalized,
        ];

        return [
            'contract' => 'ERP-COA-UNIFIED-PT-I04-P07',
            'mode' => 'PURE_ATOMIC_WRITER_BLUEPRINT_NO_DB',
            'status' => 'BLUEPRINT_PREPARED_POSTING_LOCKED',
            'company_code' => $company,
            'general_posting_id' => $id,
            'expected_current_version' => $version,
            'next_posting_version' => $version + 1,
            'journal_source_key' => $sourceKey,
            'snapshot_sha256' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'debit' => PtJournalDraftPlanner::centsToDecimal($debit),
            'credit' => PtJournalDraftPlanner::centsToDecimal($credit),
            'lines' => $normalized,
            'atomic_boundary' => [
                'LOCK_GP_AND_REVALIDATE_FINGERPRINT_VERSION_PT_STATUS',
                'CHECK_PERIOD_ACCESS_MATRIX_SOURCE_CALLBACKS_AND_LINK_IDEMPOTENCY',
                'WRITE_PT_JOURNAL_HEADER_AND_LINES',
                'WRITE_PT_GP_VERSION_LINK_AND_UPDATE_GP_STATUS',
                'INVOKE_ALL_COMPATIBLE_AFTER_HOOKS_OR_ROLLBACK',
                'COMMIT_ONE_TRANSACTION_ONLY',
            ],
            'posting_enabled' => false,
            'database_writes' => 0,
        ];
    }
}
