<?php

namespace App\Services\Finance;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Schema-exact, pure SQL insert payload for ONE PT/ONE GP version.
 * Only P02/P07-validated account/amount snapshots may enter this contract.
 * No SQL connection, post operation or permission is exposed here.
 */
final class PtAtomicSqlWriteSetCandidate
{
    public function __construct(private readonly PtSingleWriterTransactionBlueprint $blueprint)
    {
    }

    public function build(array $gp, array $journal): array
    {
        $plan = $this->blueprint->build($gp, $journal);
        $businessDate = (string) ($gp['business_date'] ?? '');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $businessDate);
        if (!$date || $date->format('Y-m-d') !== $businessDate) {
            throw new InvalidArgumentException('Tanggal bisnis GP harus berupa YYYY-MM-DD yang valid.');
        }
        $reference = trim((string) ($gp['reference_no'] ?? $gp['posting_no'] ?? ''));
        if ($reference === '' || mb_strlen($reference) > 120) {
            throw new InvalidArgumentException('Referensi GP wajib tersedia, maksimal 120 karakter.');
        }
        $description = trim((string) ($gp['description'] ?? ''));
        $rows = [];
        foreach (array_values($journal['lines']) as $index => $line) {
            $canonical = $plan['lines'][$index];
            foreach (['company_code', 'company_coa_id', 'account_code', 'account_name', 'debit', 'credit'] as $key) {
                if ((string) ($line[$key] ?? '') !== (string) $canonical[$key]) {
                    throw new InvalidArgumentException('Snapshot baris dan blueprint tidak identik: '.$key);
                }
            }
            $type = trim((string) ($line['account_type'] ?? ''));
            $normal = strtoupper(trim((string) ($line['normal_balance'] ?? '')));
            if ($type === '' || mb_strlen($type) > 40 || !in_array($normal, ['DEBIT', 'CREDIT'], true)
                || trim((string) ($line['account_code'] ?? '')) === ''
                || mb_strlen((string) ($line['account_code'] ?? '')) > 32
                || trim((string) ($line['account_name'] ?? '')) === ''
                || mb_strlen((string) ($line['account_name'] ?? '')) > 180) {
                throw new InvalidArgumentException('Metadata tipe, normal balance atau kode akun PT tidak valid.');
            }
            $rows[] = [
                'line_no' => $index + 1,
                'company_code' => $plan['company_code'],
                'company_coa_id' => $canonical['company_coa_id'],
                'account_code' => $canonical['account_code'],
                'account_name' => $canonical['account_name'],
                'account_type' => $type,
                'normal_balance' => $normal,
                'description' => trim((string) ($line['description'] ?? '')),
                'debit' => $canonical['debit'],
                'credit' => $canonical['credit'],
            ];
        }

        return [
            'contract' => 'ERP-COA-UNIFIED-PT-I04-P10',
            'mode' => 'PURE_SCHEMA_EXACT_SQL_WRITESET_POST_LOCKED',
            'company_code' => $plan['company_code'],
            'general_posting_id' => $plan['general_posting_id'],
            'expected_current_version' => $plan['expected_current_version'],
            'next_posting_version' => $plan['next_posting_version'],
            'source_fingerprint' => (string) $gp['source_fingerprint'],
            'journal_header' => [
                'company_code' => $plan['company_code'],
                'journal_date' => $businessDate,
                'business_date' => $businessDate,
                'outlet_id' => $gp['outlet_id'] ?? null,
                'marking' => (string) ($gp['marking'] ?? 'MARKING'),
                'source_type' => 'GENERAL',
                'source_id' => $plan['general_posting_id'],
                'source_key' => $plan['journal_source_key'],
                'reference_no' => $reference,
                'description' => $description,
                'status' => 'POSTED',
                'total_debit' => $plan['debit'],
                'total_credit' => $plan['credit'],
                'snapshot_sha256' => $plan['snapshot_sha256'],
            ],
            'journal_lines' => $rows,
            'gp_link' => [
                'company_code' => $plan['company_code'],
                'general_posting_id' => $plan['general_posting_id'],
                'posting_version' => $plan['next_posting_version'],
                'source_key' => $plan['journal_source_key'],
                'source_snapshot_sha256' => $plan['snapshot_sha256'],
            ],
            'sql_transaction_order' => [
                'LOCK_AND_VALIDATE_GP_SOURCE_VERSION_SCOPE_PERIOD',
                'CHECK_NO_LEGACY_GP_OR_SOURCE_KEY_AND_NO_PT_LINK',
                'VERIFY_ALL_PT_COA_SEMANTICS_AND_AUTHORIZED_CALLBACKS',
                'INSERT_PT_HEADER_LINES_AND_GP_LINK',
                'COMPARE_AND_SWAP_GP_VERSION_STATUS',
                'EXECUTE_VERIFIED_CALLBACKS_IN_SAME_SQL_TRANSACTION',
                'COMMIT_OR_ROLLBACK_ALL',
            ],
            'posting_enabled' => false,
            'database_writes' => 0,
        ];
    }
}
