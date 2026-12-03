<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Read-only FK inventory; deliberately no full-scan COUNT(*) on 40GB+ production. */
final class ErpCoaFinanceV1I06LegacyFkAuditCommand extends Command
{
    protected $signature = 'erp-coa-finance:i06-legacy-fk-audit {--include-indexes : Print legacy GL indexes available for bounded history probes}';
    protected $description = 'List live FKs referencing legacy Chart of Accounts; never mutate data or run full table scans.';

    public function handle(): int
    {
        try {
            $driver = DB::connection()->getDriverName();
            if ($driver !== 'mysql') {
                $this->line(json_encode(['contract' => 'ERP-COA-FINANCE-V1-I06',
                    'status' => 'BLOCKED_UNSUPPORTED_DB_DRIVER', 'driver' => $driver,
                    'database_writes' => 0, 'live_fk_row_counts_verified' => false], JSON_PRETTY_PRINT));
                return self::FAILURE;
            }
            $fk = DB::select('SELECT TABLE_NAME, COLUMN_NAME, CONSTRAINT_NAME
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE REFERENCED_TABLE_SCHEMA = DATABASE()
                  AND REFERENCED_TABLE_NAME = ?
                ORDER BY TABLE_NAME, COLUMN_NAME, CONSTRAINT_NAME', ['finance_chart_of_accounts']);
            $indexes = [];
            if ($this->option('include-indexes')) {
                foreach (['finance_journal_entries', 'finance_journal_entry_lines', 'finance_general_postings'] as $name) {
                    if (! Schema::hasTable($name)) continue;
                    $rows = DB::select('SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX
                        FROM information_schema.STATISTICS
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                        ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$name]);
                    $indexes[$name] = array_map(static fn ($row) => (array) $row, $rows);
                }
            }
            $report = [
                'contract' => 'ERP-COA-FINANCE-V1-I06', 'mode' => 'READ_ONLY',
                'status' => 'LIVE_FK_METADATA_CAPTURED_POSTING_GATE_STILL_BLOCKED',
                'legacy_fk_constraints' => count($fk),
                'references' => array_map(static fn ($row) => (array) $row, $fk),
                'index_evidence' => $indexes,
                'live_fk_row_counts_verified' => false,
                'journal_balance_tie_out_verified' => false,
                'backup_restore_verified' => false,
                'production_posting_armed' => false, 'database_writes' => 0,
                'next' => 'Finance + DBA must separately verify bounded reference counts, balances, period locks, backup/restore before any cutover.',
            ];
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('I06 live FK audit blocked: '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
