<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Online-only index creation, opt-in. Never executes as a migration or during installer. */
final class ErpV11I22FinanceIndexesCommand extends Command
{
    protected $signature = 'erp-v11:i22-finance-indexes
        {--apply : Execute the reviewed index DDL after a verified backup}
        {--confirm= : Must be I22-INDEX-APPROVED to apply}';
    protected $description = 'Audit index coverage; optionally add the account/journal lookup index with LOCK=NONE.';

    public function handle(): int
    {
        $table = 'finance_journal_entry_lines';
        $name = 'fin_v11_i22_acc_journal_idx';
        $columns = ['account_id', 'journal_entry_id'];
        if (DB::getDriverName() !== 'mysql') {
            $this->error('Index command requires MySQL/MariaDB.');
            return self::FAILURE;
        }
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'account_id') || ! Schema::hasColumn($table, 'journal_entry_id')) {
            $this->error('Journal-line schema prerequisites missing.');
            return self::FAILURE;
        }
        $indexes = DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())->where('table_name', $table)
            ->orderBy('index_name')->orderBy('seq_in_index')->get(['index_name','column_name'])
            ->groupBy('index_name')->map(fn ($rows) => $rows->pluck('column_name')->all())->all();
        foreach ($indexes as $key => $existing) {
            if (array_slice($existing, 0, count($columns)) === $columns) {
                $this->info('COVERED by '.$key.'; no index changes required.');
                return self::SUCCESS;
            }
        }
        if (isset($indexes[$name])) {
            $this->error('CONFLICT: index name exists with different columns.');
            return self::FAILURE;
        }
        $sql = 'ALTER TABLE `finance_journal_entry_lines` ADD INDEX `fin_v11_i22_acc_journal_idx` (`account_id`, `journal_entry_id`), ALGORITHM=INPLACE, LOCK=NONE';
        $this->warn('MISSING INDEX. Proposed nonblocking DDL: '.$sql);
        $this->warn('Large tables may still incur metadata-lock waits and index build I/O; plan a DBA maintenance window.');
        if (! $this->option('apply')) {
            $this->line('Read-only inspection complete. --apply requires a reviewed backup and explicit confirmation.');
            return self::SUCCESS;
        }
        if ($this->option('confirm') !== 'I22-INDEX-APPROVED') {
            $this->error('Apply denied: --confirm=I22-INDEX-APPROVED required.');
            return self::FAILURE;
        }
        try {
            // No fallback to a blocking algorithm if the database refuses LOCK=NONE.
            DB::statement($sql);
            $this->info('Index DDL completed. Run without --apply to verify coverage.');
            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('Index DDL failed safely; no blocking fallback: '.$error->getMessage());
            return self::FAILURE;
        }
    }
}
