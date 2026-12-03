<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read-only gate before an explicitly scoped legacy CoA AND journal deletion.
 * No migration, no post, no FK override, and no full-table ledger aggregate.
 */
final class ErpCoaUnifiedPtI01AuditCommand extends Command
{
    protected $signature = 'erp-coa:unified-pt-audit
        {--company=ALL : ALL, BKJB, MDMF or APB}
        {--sample=20 : Maximum recent journal headers examined per PT (1..50)}
        {--json : Return machine-readable JSON}';

    protected $description = 'Read-only CoA-per-PT and historical-journal deletion impact preflight';

    private const COMPANIES = ['BKJB', 'MDMF', 'APB'];
    private const COMPANY_COA = ['V11' => 'finance_v11_company_coas', 'FINANCE_V1' => 'finance_v1_i03_company_coas'];
    private const LEGACY_COA = 'finance_chart_of_accounts';

    public function handle(): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $sampleRaw = (string) $this->option('sample');
        if (!in_array($company, [...self::COMPANIES, 'ALL'], true)
            || !preg_match('/^(?:[1-9]|[1-4][0-9]|50)$/', $sampleRaw)) {
            $this->error('Validasi: --company=BKJB|MDMF|APB|ALL dan --sample=1..50.');
            return self::FAILURE;
        }

        $selected = $company === 'ALL' ? self::COMPANIES : [$company];
        $required = [self::LEGACY_COA, 'finance_journal_entries', 'finance_journal_entry_lines',
            'finance_general_postings', 'finance_general_posting_journals', ...array_values(self::COMPANY_COA)];
        $tables = [];
        foreach ($required as $table) $tables[$table] = Schema::hasTable($table);

        $result = [
            'contract' => 'ERP-COA-UNIFIED-PT-I01',
            'mode' => 'READ_ONLY_NO_HTTP_SCOPE',
            'decision' => 'OPTION_B_DELETE_LEGACY_COA_AND_HISTORICAL_JOURNALS',
            'company_scope' => $selected,
            'legacy_delete_armed' => false,
            'legacy_journal_delete_armed' => false,
            'sample_limit_per_pt' => (int) $sampleRaw,
            'missing_tables' => array_keys(array_filter($tables, static fn ($exists) => !$exists)),
            'company_coa' => [],
            'company_master_differences' => [],
            'header_bkjb_mdmf' => ['status' => 'NOT_CHECKED'],
            'legacy_foreign_keys' => ['status' => 'NOT_CHECKED', 'items' => []],
            'recent_journal_probes' => [],
            'deletion_manifest' => ['status' => 'NOT_DEFINED', 'approved_targets' => [], 'row_counts' => 'NOT_ESTABLISHED'],
            'blockers' => [],
            'database_writes' => 0,
            'schema_writes' => 0,
            'gp_drafts_created' => 0,
            'gl_writes' => 0,
            'runtime_http_verified' => false,
        ];

        try {
            foreach (self::COMPANY_COA as $kind => $table) {
                foreach ($selected as $pt) $result['company_coa'][$kind][$pt] = $this->companyCoaSummary($table, $pt);
            }
            foreach ($selected as $pt) $result['company_master_differences'][$pt] = $this->masterDiff($pt);
            $result['legacy_coa'] = $this->legacySummary();
            $result['header_bkjb_mdmf'] = $this->headerParity();
            $result['legacy_foreign_keys'] = $this->foreignKeyInventory();
            foreach ($selected as $pt) $result['recent_journal_probes'][$pt] = $this->journalProbe($pt, (int) $sampleRaw);
        } catch (Throwable $e) {
            $result['blockers'][] = 'AUDIT_QUERY_FAILURE';
            $result['error_class'] = get_class($e);
            // Avoid leaking SQL credentials, paths or raw statement details.
            $result['status'] = 'AUDIT_INCOMPLETE_SAFE_STOP';
            $this->writeResult($result);
            return self::FAILURE;
        }

        if ($result['missing_tables']) $result['blockers'][] = 'REQUIRED_TABLES_MISSING';
        if ($result['header_bkjb_mdmf']['status'] !== 'MATCH') $result['blockers'][] = 'BKJB_MDMF_HEADER_PARITY_NOT_VERIFIED';
        if ($result['legacy_foreign_keys']['status'] !== 'VERIFIED') $result['blockers'][] = 'LEGACY_FK_METADATA_NOT_VERIFIED';
        if (count($result['legacy_foreign_keys']['items'])) $result['blockers'][] = 'LEGACY_REFERENCED_BY_FOREIGN_KEYS';
        $result['blockers'] = array_values(array_unique(array_merge($result['blockers'], [
            'DESTRUCTIVE_TARGET_TABLE_AND_DATE_SCOPE_NOT_APPROVED',
            'POSTED_HISTORY_OPENING_BALANCE_AND_TAX_IMPACT_NOT_APPROVED',
            'BACKUP_RESTORE_AND_FINANCE_DBA_SIGNOFF_REQUIRED',
            'PRODUCER_CONSUMER_CODE_CUTOVER_NOT_COMPLETE',
        ])));
        $result['status'] = 'SOURCE_INVENTORY_READY_DELETION_BLOCKED';
        $this->writeResult($result);
        return self::SUCCESS;
    }

    private function companyCoaSummary(string $table, string $company): array
    {
        if (!Schema::hasTable($table)) return ['status' => 'TABLE_MISSING', 'all' => null, 'active_postable' => null];
        $base = DB::table($table)->where('company_code', $company);
        return [
            'status' => 'AVAILABLE',
            'all' => (clone $base)->count(),
            'active_postable' => (clone $base)->where('is_active', true)->where('is_postable', true)->where('is_header', false)->count(),
        ];
    }

    private function legacySummary(): array
    {
        if (!Schema::hasTable(self::LEGACY_COA)) return ['status' => 'TABLE_MISSING'];
        return [
            'status' => 'PRESENT',
            'all' => DB::table(self::LEGACY_COA)->count(),
            'active_postable' => DB::table(self::LEGACY_COA)->where('is_active', true)->where('is_postable', true)->count(),
            'company_code_column_present' => Schema::hasColumn(self::LEGACY_COA, 'company_code'),
        ];
    }

    private function masterDiff(string $company): array
    {
        foreach (self::COMPANY_COA as $table) {
            if (!Schema::hasTable($table)) return ['status' => 'MASTER_TABLE_MISSING'];
        }
        $codes = [];
        foreach (self::COMPANY_COA as $kind => $table) {
            $codes[$kind] = [];
            $rows = DB::table($table)->where('company_code', $company)
                ->get(['code', 'name', 'account_type', 'normal_balance', 'is_header', 'is_postable', 'is_active']);
            if ($rows->isEmpty()) return ['status' => 'AT_LEAST_ONE_MASTER_NOT_IMPORTED'];
            foreach ($rows as $row) {
                $codes[$kind][(string) $row->code] = implode('|', [
                    trim((string) $row->name), (string) $row->account_type,
                    (string) ($row->normal_balance ?? ''), (int) $row->is_header,
                    (int) $row->is_postable, (int) $row->is_active,
                ]);
            }
        }
        $different = [];
        foreach (array_unique([...array_keys($codes['V11']), ...array_keys($codes['FINANCE_V1'])]) as $code) {
            if (($codes['V11'][$code] ?? null) !== ($codes['FINANCE_V1'][$code] ?? null)) $different[] = $code;
        }
        return ['status' => $different ? 'REQUIRES_FINANCE_MASTER_SELECTION' : 'CODE_FIELDS_MATCH',
            'difference_count' => count($different), 'example_codes' => array_slice($different, 0, 20),
            'note' => 'Compare source_row, parent hierarchy, bank account semantics and source fingerprints separately before choosing the master.'];
    }

    private function headerParity(): array
    {
        $answer = ['status' => 'SOURCE_NOT_SELECTED', 'source' => null, 'bkjb_headers' => null,
            'mdmf_headers' => null, 'mismatch_count' => null, 'examples' => []];
        // Prefer the imported V11 master. The audit never silently mixes V11 and Finance V1.
        $source = 'finance_v11_company_coas';
        if (!Schema::hasTable($source)) return $answer;
        $rows = [];
        foreach (['BKJB', 'MDMF'] as $pt) {
            $rows[$pt] = DB::table($source)->where('company_code', $pt)
                ->get(['id', 'code', 'name', 'account_type', 'normal_balance', 'parent_account_id', 'level_no', 'is_header']);
            if ($rows[$pt]->isEmpty()) return [...$answer, 'status' => 'MASTER_NOT_IMPORTED_FOR_BOTH_PT'];
        }
        $indexed = [];
        $invalidParents = [];
        foreach (['BKJB', 'MDMF'] as $pt) {
            $byId = $rows[$pt]->keyBy('id');
            $indexed[$pt] = [];
            foreach ($rows[$pt] as $row) {
                if (!(bool) $row->is_header) continue;
                $parent = $row->parent_account_id ? $byId->get($row->parent_account_id) : null;
                if ($row->parent_account_id && !$parent) $invalidParents[] = (string) $pt.'/'.(string) $row->code;
                $indexed[$pt][(string) $row->code] = implode('|', [
                    (string) ($parent->code ?? ''), (string) $row->level_no,
                    (string) $row->account_type, (string) ($row->normal_balance ?? ''),
                    mb_strtolower(trim((string) $row->name)),
                ]);
            }
        }
        $mismatches = [];
        foreach (array_unique([...array_keys($indexed['BKJB']), ...array_keys($indexed['MDMF'])]) as $code) {
            if (($indexed['BKJB'][$code] ?? null) !== ($indexed['MDMF'][$code] ?? null)) $mismatches[] = $code;
        }
        return [
            'status' => $mismatches || $invalidParents || !$indexed['BKJB'] || !$indexed['MDMF'] ? 'MISMATCH' : 'MATCH',
            'source' => $source,
            'bkjb_headers' => count($indexed['BKJB']), 'mdmf_headers' => count($indexed['MDMF']),
            'mismatch_count' => count($mismatches), 'examples' => array_slice($mismatches, 0, 12),
            'orphan_parent_count' => count($invalidParents), 'orphan_parent_examples' => array_slice($invalidParents, 0, 12),
            'apb_excluded' => true, 'merged_preview_is_read_only' => true,
        ];
    }

    private function foreignKeyInventory(): array
    {
        if (DB::connection()->getDriverName() !== 'mysql')
            return ['status' => 'MYSQL_METADATA_ONLY', 'items' => []];
        $rows = DB::select('SELECT TABLE_NAME, COLUMN_NAME, CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ?
            ORDER BY TABLE_NAME, COLUMN_NAME LIMIT 200', [self::LEGACY_COA]);
        return [
            'status' => count($rows) >= 200 ? 'TRUNCATED' : 'VERIFIED',
            'items' => array_map(static fn ($row) => [
                'table' => (string) $row->TABLE_NAME,
                'column' => (string) $row->COLUMN_NAME,
                'constraint' => (string) $row->CONSTRAINT_NAME,
            ], $rows),
        ];
    }

    private function journalProbe(string $company, int $sample): array
    {
        if (!Schema::hasTable('finance_journal_entries') || !Schema::hasTable('finance_journal_entry_lines'))
            return ['status' => 'TABLE_MISSING'];
        $headers = DB::table('finance_journal_entries')->where('company_code', $company)
            ->orderByDesc('id')->limit($sample)->get(['id', 'status', 'source_type']);
        $ids = $headers->pluck('id')->all();
        $lineCount = $ids ? DB::table('finance_journal_entry_lines')->whereIn('journal_entry_id', $ids)->count() : 0;
        $statuses = [];
        foreach ($headers as $header) $statuses[(string) $header->status] = ($statuses[(string) $header->status] ?? 0) + 1;
        return [
            'status' => 'SAMPLE_ONLY_NOT_A_FULL_HISTORY_COUNT',
            'sampled_headers' => $headers->count(),
            'sampled_lines_with_legacy_account_fk' => $lineCount,
            'sample_statuses' => $statuses,
            'has_posted_history' => DB::table('finance_journal_entries')
                ->where('company_code', $company)->where('status', 'POSTED')->exists(),
            'history_full_count' => 'NOT_SCANNED_DB_SIZE_SAFETY',
            'data_deleted' => false,
        ];
    }

    private function writeResult(array $result): void
    {
        $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ((bool) $this->option('json')) $this->line($json);
        else {
            $this->line('CoA per-PT preflight: '.($result['status'] ?? 'UNKNOWN'));
            $this->line('Legacy deletion: BLOCKED. Use --json for details.');
        }
    }
}
