<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/** Metadata/one-GP audit only. Never unions old and new journals. */
final class PtGpGlSqlConsumerContract
{
    public function inspect(string $company, ?string $postingId = null): array
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, ['ALL', 'BKJB', 'MDMF', 'APB'], true)) {
            throw new InvalidArgumentException('Gunakan --company=BKJB, MDMF, APB atau ALL.');
        }
        if ($postingId !== null && $company === 'ALL') {
            throw new InvalidArgumentException('Audit GP tunggal memerlukan PT spesifik.');
        }
        $tables = [
            'finance_pt_journal_entries', 'finance_pt_journal_lines',
            'finance_pt_general_posting_links', 'finance_v11_company_coas',
            'finance_general_postings', 'finance_general_posting_journals',
            'finance_journal_entries', 'finance_journal_entry_lines',
        ];
        $missing = array_values(array_filter($tables, static fn (string $t): bool => !Schema::hasTable($t)));
        $fk = [];
        $fkScan = 'NOT_AVAILABLE';
        $issues = [];
        if (DB::connection()->getDriverName() === 'mysql') {
            try {
                $fk = array_map(static fn ($r): array => [
                    'table' => (string) $r->TABLE_NAME,
                    'column' => (string) $r->COLUMN_NAME,
                    'references_table' => (string) $r->REFERENCED_TABLE_NAME,
                    'references_column' => (string) $r->REFERENCED_COLUMN_NAME,
                    'constraint' => (string) $r->CONSTRAINT_NAME,
                ], DB::select(
                    'SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME, CONSTRAINT_NAME
                       FROM information_schema.KEY_COLUMN_USAGE
                      WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IN (?, ?, ?, ?)
                      ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION LIMIT 201',
                    [DB::connection()->getDatabaseName(), 'finance_journal_entries',
                        'finance_journal_entry_lines', 'finance_pt_journal_entries', 'finance_pt_journal_lines']
                ));
                $fkScan = count($fk) > 200 ? 'TRUNCATED_REVIEW_REQUIRED' : 'COMPLETE_FOR_FOUR_JOURNAL_TABLES';
                if (count($fk) > 200) {
                    $fk = array_slice($fk, 0, 200);
                    $issues[] = 'FK_INVENTORY_TRUNCATED';
                }
            } catch (Throwable $e) {
                $fkScan = 'METADATA_QUERY_FAILED';
                $issues[] = 'FK_METADATA_QUERY_FAILED_CHECK_DATABASE_PERMISSIONS';
            }
        } else {
            $issues[] = 'MYSQL_FK_METADATA_NOT_VERIFIED';
        }
        $legacyConsumers = array_values(array_unique(array_map(
            static fn (array $row): string => $row['table'],
            array_filter($fk, static fn (array $row): bool => in_array(
                $row['references_table'], ['finance_journal_entries', 'finance_journal_entry_lines'], true
            ))
        )));

        $posting = null;
        if ($postingId !== null && $missing === []) {
            $posting = (new PtGpLedgerConsumerCompatibilityService())->inspect($company, $postingId);
            $issues = array_merge($issues, $posting['issues'] ?? []);
        } elseif ($postingId !== null) {
            $issues[] = 'SINGLE_GP_AUDIT_SKIPPED_UNTIL_SCHEMA_READY';
        }
        if ($missing !== []) $issues[] = 'JOURNAL_OR_LINK_SCHEMA_MISSING';
        if ($legacyConsumers !== []) $issues[] = 'LEGACY_FK_CONSUMERS_STILL_REFER_TO_OLD_JOURNAL';
        $issues = array_merge($issues, [
            'GP_ACTIVE_WRITER_STILL_LEGACY',
            'GL_ACTIVE_CONSUMER_STILL_LEGACY',
            'CALLBACK_I11_I18_PT_ID_NOT_COMPATIBLE',
            'PERIOD_AND_HTTP_ACCESS_MATRIX_CERTIFICATION_PENDING',
            'HISTORICAL_GP_GL_TRIAL_BALANCE_AND_OPENING_BALANCE_SIGNOFF_PENDING',
            'FINANCE_CONTROLLER_DBA_SIGNOFF_PENDING',
        ]);

        return [
            'contract' => 'ERP-COA-UNIFIED-PT-I04-P10',
            'mode' => 'CLI_READ_ONLY_SCHEMA_AND_ONE_GP_NO_HTTP',
            'status' => 'SQL_WRITER_AND_GP_GL_CONSUMER_CUTOVER_BLOCKED',
            'company_code' => $company,
            'general_posting_id' => $postingId,
            'missing_tables' => $missing,
            'foreign_key_inventory' => $fk,
            'foreign_key_scan' => $fkScan,
            'legacy_fk_consumer_tables' => $legacyConsumers,
            'single_gp_source' => $posting,
            'gp_active_writer' => 'LEGACY_UNCHANGED',
            'gl_active_consumer' => 'LEGACY_UNCHANGED',
            'bkjb_mdmf_header_preview_only' => true,
            'apb_independent' => true,
            'blocking_codes' => array_values(array_unique($issues)),
            'writer_armed' => false,
            'http_scope_verified' => false,
            'database_writes' => 0,
            'gp_drafts_created' => 0,
            'gl_writes' => 0,
        ];
    }
}
