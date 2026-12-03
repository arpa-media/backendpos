<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceFinancialStatementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read-only Finance benchmark and index coverage audit.
 * Deliberately never caches balances, writes reporting tables or issues DDL.
 */
final class ErpV11I22FinancePerformanceCommand extends Command
{
    protected $signature = 'erp-v11:i22-finance-performance
        {--outlet-id= : Authorized staging outlet ULID for read-only report benchmarks}
        {--from= : First business date YYYY-MM-DD}
        {--to= : Last business date YYYY-MM-DD}
        {--marking=UNMARKING : UNMARKING, MARKING, or ALL}
        {--runs=1 : Number of benchmark rounds, maximum 5}
        {--budget-ms=5000 : Per-report latency budget in milliseconds}
        {--indexes : Audit index coverage only, no schema changes}';

    protected $description = 'ERP V11 I22: read-only Finance query latency and index audit; no data modifications.';

    public function handle(FinanceFinancialStatementService $reports): int
    {
        $this->auditIndexes();
        $outlet = trim((string) $this->option('outlet-id'));
        if ($outlet === '') {
            $this->line('Index audit complete. Supply --outlet-id to benchmark one outlet (read-only).');
            return self::SUCCESS;
        }
        if (! preg_match('/^[0-9a-hjkmnp-tv-z]{26}$/i', $outlet)) {
            $this->error('Outlet ID must be a 26-character ULID.');
            return self::FAILURE;
        }
        if (! Schema::hasTable('outlets') || ! DB::table('outlets')->where('id', $outlet)->exists()) {
            $this->error('Outlet not found in current database.');
            return self::FAILURE;
        }
        $from = trim((string) $this->option('from')) ?: now('Asia/Makassar')->startOfMonth()->toDateString();
        $to = trim((string) $this->option('to')) ?: now('Asia/Makassar')->toDateString();
        if (! $this->dateValid($from) || ! $this->dateValid($to) || $from > $to) {
            $this->error('Invalid business-date range. Use YYYY-MM-DD with --from <= --to.');
            return self::FAILURE;
        }
        $marking = strtoupper((string) $this->option('marking'));
        if (! in_array($marking, ['ALL', 'MARKING', 'UNMARKING'], true)) {
            $this->error('Invalid marking.');
            return self::FAILURE;
        }
        $runs = (int) $this->option('runs');
        $budget = (int) $this->option('budget-ms');
        if ($runs < 1 || $runs > 5 || $budget < 1) {
            $this->error('Runs must be 1–5 and budget-ms must be positive.');
            return self::FAILURE;
        }
        $compareFrom = date('Y-m-d', strtotime($from.' -1 month'));
        $compareTo = date('Y-m-d', strtotime($to.' -1 month'));
        $scope = 'OUTLET:'.$outlet;
        $ids = [$outlet];
        $metrics = ['queries' => 0, 'query_ms' => 0.0];
        DB::listen(static function ($query) use (&$metrics): void {
            $metrics['queries']++;
            $metrics['query_ms'] += (float) $query->time;
        });
        $fail = false;
        $this->info('I22 Finance read-only benchmark: '.$scope.' · '.$from.'..'.$to.' · '.$marking);
        $this->warn('Timings are environment-specific. No reports, ledgers, postings or caches will be written.');
        $tasks = [
            'profit-loss' => fn () => $reports->profitLoss([
                'scope'=>$scope,'marking'=>$marking,'date_basis'=>'BUSINESS',
                'date_from'=>$from,'date_to'=>$to,'compare_from'=>$compareFrom,'compare_to'=>$compareTo,
            ], $ids, false),
            'balance-sheet' => fn () => $reports->balanceSheet([
                'scope'=>$scope,'marking'=>$marking,'as_of'=>$to,'compare_as_of'=>$compareTo,
            ], $ids, false),
            'cash-flow' => fn () => $reports->cashFlow([
                'scope'=>$scope,'marking'=>$marking,'date_from'=>$from,'date_to'=>$to,
                'compare_from'=>$compareFrom,'compare_to'=>$compareTo,
            ], $ids, false),
        ];
        for ($run = 1; $run <= $runs; $run++) {
            foreach ($tasks as $name => $operation) {
                $beforeQ = $metrics['queries'];
                $beforeMs = $metrics['query_ms'];
                $start = hrtime(true);
                try {
                    $report = $operation();
                    $elapsed = (hrtime(true) - $start) / 1_000_000;
                    $queries = $metrics['queries'] - $beforeQ;
                    $dbMs = $metrics['query_ms'] - $beforeMs;
                    $sections = count($report['sections'] ?? []);
                    $this->line(sprintf('Run %d %-14s %8.1f ms | SQL %8.1f ms / %3d queries | %d sections%s',
                        $run, $name, $elapsed, $dbMs, $queries, $sections, $elapsed > $budget ? ' [BUDGET EXCEEDED]' : ''));
                    if ($elapsed > $budget) $fail = true;
                } catch (Throwable $error) {
                    $this->error($name.' failed: '.$error->getMessage());
                    $fail = true;
                }
            }
        }
        return $fail ? self::FAILURE : self::SUCCESS;
    }

    private function auditIndexes(): void
    {
        $checks = [
            'finance_journal_entry_lines' => [['account_id', 'journal_entry_id'], ['journal_entry_id']],
            'finance_journal_entries' => [['outlet_id', 'business_date'], ['company_code', 'business_date'], ['status', 'journal_date']],
            'finance_financial_statement_rules' => [['account_id']],
        ];
        foreach ($checks as $table => $requiredPrefixes) {
            if (! Schema::hasTable($table)) {
                $this->warn($table.': MISSING (check migrations)');
                continue;
            }
            $indexes = DB::table('information_schema.statistics')
                ->where('table_schema', DB::getDatabaseName())
                ->where('table_name', $table)
                ->orderBy('index_name')->orderBy('seq_in_index')
                ->get(['index_name','column_name'])
                ->groupBy('index_name')
                ->map(fn ($cols) => $cols->pluck('column_name')->all())
                ->all();
            foreach ($requiredPrefixes as $prefix) {
                $found = false;
                foreach ($indexes as $columns) {
                    if (array_slice($columns, 0, count($prefix)) === $prefix) { $found = true; break; }
                }
                $this->line(($found ? '[OK] ' : '[ADVISORY] ').$table.' ('.implode(', ', $prefix).')');
            }
        }
        $this->line('Index audit is read-only; missing indexes require EXPLAIN review and separately approved DBA DDL.');
    }

    private function dateValid(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }
}
