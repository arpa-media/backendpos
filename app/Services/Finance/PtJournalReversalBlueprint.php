<?php

namespace App\Services\Finance;

use InvalidArgumentException;

/** Pure PT CoA reversal candidate; never inserts a reversal journal or reopens GP. */
final class PtJournalReversalBlueprint
{
    public function prepare(array $entry, array $linkedGp, array $originalLines, string $reversalDate, string $reason): array
    {
        PtJournalPeriodEvidenceService::assertDate($reversalDate);
        $pt = strtoupper(trim((string) ($entry['company_code'] ?? '')));
        $id = (string) ($entry['id'] ?? '');
        if (!in_array($pt, ['BKJB', 'MDMF', 'APB'], true) || !$this->ulid($id)
            || (string) ($entry['status'] ?? '') !== 'POSTED'
            || (string) ($entry['source_type'] ?? '') !== 'GENERAL') {
            throw new InvalidArgumentException('Hanya jurnal GENERAL POSTED milik PT sah dapat dipreview untuk reversal.');
        }
        if (!empty($entry['reversal_journal_id']) || !empty($entry['reversal_of_journal_id'])) {
            throw new InvalidArgumentException('Jurnal sudah direversal atau merupakan jurnal reversal.');
        }
        $gpId = (string) ($linkedGp['general_posting_id'] ?? '');
        $version = $linkedGp['posting_version'] ?? null;
        if (!$this->ulid($gpId) || (string) ($linkedGp['journal_entry_id'] ?? '') !== $id
            || (string) ($entry['source_id'] ?? '') !== $gpId
            || strtoupper((string) ($linkedGp['company_code'] ?? '')) !== $pt
            || !is_int($version) || $version < 1) {
            throw new InvalidArgumentException('Tautan GP, versi dan jurnal PT tidak cocok.');
        }
        foreach (['journal_date', 'business_date'] as $date) {
            PtJournalPeriodEvidenceService::assertDate((string) ($entry[$date] ?? ''));
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Alasan reversal wajib dan maksimal 500 karakter.');
        }
        if (count($originalLines) < 2 || count($originalLines) > 100) {
            throw new InvalidArgumentException('Jurnal asli harus memiliki 2–100 baris.');
        }

        $originalDebit = 0;
        $originalCredit = 0;
        $swapped = [];
        foreach (array_values($originalLines) as $index => $line) {
            if (!is_array($line) || strtoupper((string) ($line['company_code'] ?? '')) !== $pt
                || !$this->ulid((string) ($line['company_coa_id'] ?? ''))
                || trim((string) ($line['account_code'] ?? '')) === ''
                || trim((string) ($line['account_type'] ?? '')) === ''
                || trim((string) ($line['normal_balance'] ?? '')) === '') {
                throw new InvalidArgumentException('Akun reversal harus memakai snapshot CoA milik PT asal.');
            }
            $debit = PtJournalDraftPlanner::decimalToCents($line['debit'] ?? '0');
            $credit = PtJournalDraftPlanner::decimalToCents($line['credit'] ?? '0');
            if (($debit === 0 && $credit === 0) || ($debit > 0 && $credit > 0)) {
                throw new InvalidArgumentException('Setiap baris reversal harus tepat satu sisi debit/kredit.');
            }
            $originalDebit += $debit;
            $originalCredit += $credit;
            $swapped[] = [
                'line_no' => $index + 1,
                'company_code' => $pt,
                'company_coa_id' => (string) $line['company_coa_id'],
                'account_code' => (string) $line['account_code'],
                'account_name' => (string) ($line['account_name'] ?? ''),
                'account_type' => (string) $line['account_type'],
                'normal_balance' => (string) $line['normal_balance'],
                'debit' => PtJournalDraftPlanner::centsToDecimal($credit),
                'credit' => PtJournalDraftPlanner::centsToDecimal($debit),
            ];
        }
        if ($originalDebit === 0 || $originalDebit !== $originalCredit
            || PtJournalDraftPlanner::decimalToCents((string) ($entry['total_debit'] ?? '')) !== $originalDebit
            || PtJournalDraftPlanner::decimalToCents((string) ($entry['total_credit'] ?? '')) !== $originalCredit) {
            throw new InvalidArgumentException('Saldo jurnal asal tidak cocok dengan baris reversal.');
        }

        $sourceKey = 'REVERSAL:'.$pt.':'.$id;
        $snapshot = [$pt, $id, $gpId, $version, $reversalDate, $sourceKey, $swapped];
        return [
            'contract' => 'ERP-COA-UNIFIED-PT-I04-P09',
            'mode' => 'PURE_REVERSAL_CANDIDATE_NO_DB',
            'status' => 'REVERSAL_PREVIEW_ONLY_PRODUCTION_LOCKED',
            'company_code' => $pt,
            'original_journal_id' => $id,
            'general_posting_id' => $gpId,
            'posting_version' => $version,
            'reversal_source_key_proposed' => $sourceKey,
            'reversal_journal_date' => $reversalDate,
            'business_date_candidates' => [
                'ORIGINAL' => (string) $entry['business_date'],
                'CURRENT' => $reversalDate,
            ],
            'business_date_policy_approved' => false,
            'reason' => $reason,
            'total_debit' => PtJournalDraftPlanner::centsToDecimal($originalCredit),
            'total_credit' => PtJournalDraftPlanner::centsToDecimal($originalDebit),
            'lines' => $swapped,
            'snapshot_sha256' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'required_gates' => [
                'REVERSE_DATE_AND_CUTOFF_APPROVAL_REQUIRED',
                'PT_PERIOD_AND_USER_SCOPE_HTTP_RECHECK_REQUIRED',
                'GP_LINK_REOPEN_IDEMPOTENCY_AND_SOURCE_CALLBACKS_REQUIRED',
                'APPROVED_REVERSAL_BUSINESS_DATE_POLICY_REQUIRED',
            ],
            'posting_enabled' => false,
            'database_writes' => 0,
        ];
    }

    private function ulid(string $value): bool
    {
        return preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $value) === 1;
    }
}
