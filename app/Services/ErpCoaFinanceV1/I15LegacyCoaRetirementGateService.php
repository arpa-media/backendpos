<?php

namespace App\Services\ErpCoaFinanceV1;

use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * I15 is an immutable readiness inventory, NOT a legacy table retirement engine.
 * No FK disable, no DDL, no posting switch, no ledger/data mutations.
 */
final class I15LegacyCoaRetirementGateService
{
    public const CONTRACT = 'ERP-COA-FINANCE-V1-I15';
    public const STATUS = 'BLOCKED_PENDING_LIVE_FK_BALANCE_BACKUP_AND_FINANCE_SIGNOFF';
    private const LEGACY = 'finance_chart_of_accounts';
    private const COMPANIES = ['BKJB', 'MDMF', 'APB'];
    private const EXPECTED = [
        'BKJB' => ['all' => 523, 'postable' => 410],
        'MDMF' => ['all' => 475, 'postable' => 362],
        'APB'  => ['all' => 415, 'postable' => 302],
    ];

    private function guard(Request $request): void
    {
        if (!(bool) $request->attributes->get('outlet_scope_can_adjust', false)
            || OutletScope::isLocked($request)) abort(403, 'I15 hanya untuk corporate Finance unlocked.');
        if (DB::connection()->getDriverName() !== 'mysql')
            throw ValidationException::withMessages(['database' => ['I15 memerlukan metadata MySQL live.']]);
        foreach ([self::LEGACY, I03CanonicalCoaService::MASTER,
            I06CanonicalGlBridgeService::MAP, 'finance_journal_entries',
            'finance_journal_entry_lines', 'finance_general_postings',
            'finance_general_posting_journals'] as $table) {
            if (!Schema::hasTable($table))
                throw ValidationException::withMessages(['setup' => ["Tabel {$table} tidak tersedia; cutover dilarang."]]);
        }
    }

    private function foreignKeys(): array
    {
        $rows = DB::select('SELECT TABLE_NAME, COLUMN_NAME, CONSTRAINT_NAME,
                REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ?
            ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION', [self::LEGACY]);
        return array_map(static fn ($row) => (array) $row, $rows);
    }

    private function legacyColumns(): array
    {
        // Candidate non-FK account references (not verified relationships).
        $rows = DB::select("SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME <> ?
              AND (COLUMN_NAME LIKE '%coa%' OR COLUMN_NAME IN ('account_id', 'legacy_account_id'))
            ORDER BY TABLE_NAME, COLUMN_NAME LIMIT 500", [self::LEGACY]);
        return array_map(static fn ($row) => (array) $row, $rows);
    }

    private function dependentObjects(): array
    {
        $pattern = '%'.self::LEGACY.'%';
        $queries = [
            'views' => 'SELECT TABLE_NAME AS object_name FROM information_schema.VIEWS
                WHERE TABLE_SCHEMA = DATABASE() AND VIEW_DEFINITION LIKE ? ORDER BY TABLE_NAME LIMIT 200',
            'triggers' => 'SELECT TRIGGER_NAME AS object_name FROM information_schema.TRIGGERS
                WHERE TRIGGER_SCHEMA = DATABASE() AND ACTION_STATEMENT LIKE ? ORDER BY TRIGGER_NAME LIMIT 200',
            'routines' => 'SELECT ROUTINE_NAME AS object_name FROM information_schema.ROUTINES
                WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_DEFINITION LIKE ? ORDER BY ROUTINE_NAME LIMIT 200',
        ];
        $result = [];
        foreach ($queries as $kind => $sql) {
            try {
                $rows = DB::select($sql, [$pattern]);
                $result[$kind] = ['metadata_query' => 'COMPLETED_VISIBLE_OBJECTS_ONLY',
                    'objects' => array_map(static fn ($row) => (string) $row->object_name, $rows),
                    'limit_reached' => count($rows) >= 200];
            } catch (Throwable $e) {
                // Missing metadata privileges must never be misreported as zero dependencies.
                $result[$kind] = ['metadata_query' => 'UNKNOWN_PERMISSION_OR_DRIVER_ERROR',
                    'objects' => null, 'limit_reached' => null];
            }
        }
        return $result;
    }

    private function fkIndexCoverage(array $fk): array
    {
        $tables = array_values(array_unique(array_column($fk, 'TABLE_NAME')));
        if (!$tables) return [];
        $stats = DB::table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')->whereIn('TABLE_NAME', $tables)
            ->orderBy('TABLE_NAME')->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')
            ->get(['TABLE_NAME', 'INDEX_NAME', 'COLUMN_NAME']);
        $indexes = [];
        foreach ($stats as $index)
            $indexes[$index->TABLE_NAME][$index->INDEX_NAME][] = $index->COLUMN_NAME;
        $output = [];
        foreach ($fk as $reference) {
            $columns = $indexes[$reference['TABLE_NAME']] ?? [];
            $indexed = false;
            foreach ($columns as $parts) {
                if (($parts[0] ?? null) === $reference['COLUMN_NAME']) {$indexed = true; break;}
            }
            $output[] = ['table' => $reference['TABLE_NAME'],
                'column' => $reference['COLUMN_NAME'],
                'index_leftmost' => $indexed, 'relationship_rows_verified' => false];
        }
        return $output;
    }

    private function canonicalCoverage(): array
    {
        $result = [];
        foreach (self::COMPANIES as $company) {
            $rows = DB::table(I03CanonicalCoaService::MASTER)
                ->where('company_code', $company)
                ->where('workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
                ->selectRaw('COUNT(*) AS total,
                    SUM(CASE WHEN is_postable = 1 AND is_header = 0 AND is_active = 1 THEN 1 ELSE 0 END) AS active_postable')
                ->first();
            $total = (int) ($rows->total ?? 0);
            $postable = (int) ($rows->active_postable ?? 0);
            $expected = self::EXPECTED[$company];
            $result[$company] = ['accounts' => $total,
                'active_postable' => $postable, 'expected' => $expected,
                'source_sha256' => I03CanonicalCoaService::WORKBOOK_SHA256,
                'count_match' => $total === $expected['all'] && $postable === $expected['postable']];
        }
        return $result;
    }

    private function bridgeCoverage(): array
    {
        $result = [];
        foreach (self::COMPANIES as $company) {
            $row = DB::table(I06CanonicalGlBridgeService::MAP)->where('company_code', $company)
                ->selectRaw("COUNT(*) AS total,
                    SUM(CASE WHEN status = 'APPROVED' AND is_active = 1 THEN 1 ELSE 0 END) AS active_approved,
                    SUM(CASE WHEN status <> 'APPROVED' OR is_active <> 1 THEN 1 ELSE 0 END) AS pending")
                ->first();
            $total = (int) ($row->total ?? 0);
            $approved = (int) ($row->active_approved ?? 0);
            $result[$company] = ['crosswalks' => $total,
                'approved_active' => $approved, 'pending' => (int) ($row->pending ?? 0),
                'all_approved' => $total > 0 && $approved === $total];
        }
        return $result;
    }

    private function legacyRowEstimate(): array
    {
        $rows = DB::select('SELECT TABLE_ROWS, ENGINE
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [self::LEGACY]);
        return ['estimate' => isset($rows[0]) ? (int) ($rows[0]->TABLE_ROWS ?? 0) : null,
            'engine' => $rows[0]->ENGINE ?? null, 'exact_count' => false];
    }

    public function catalog(Request $request): array
    {
        $this->guard($request);
        return ['contract' => self::CONTRACT, 'scope' => 'CORPORATE_UNLOCKED_ONLY',
            'companies' => self::COMPANIES, 'apb_independent' => true,
            'legacy_table' => self::LEGACY, 'read_only' => true,
            'can_retire_legacy_coa' => false, 'cutover_armed' => false,
            'production_readiness' => self::STATUS];
    }

    public function audit(Request $request): array
    {
        $this->guard($request);
        $foreignKeys = $this->foreignKeys();
        $objects = $this->dependentObjects();
        $columns = $this->legacyColumns();
        $canonical = $this->canonicalCoverage();
        $bridge = $this->bridgeCoverage();
        $blockers = [
            'LIVE_FK_REFERENCING_ROW_COUNTS_NOT_VERIFIED',
            'POSTED_JOURNAL_HISTORY_AND_OPENING_BALANCE_TIE_OUT_NOT_VERIFIED',
            'I06_ONE_WRITER_CANONICAL_CUTOVER_NOT_ARMED',
            'BACKUP_RESTORE_AND_PERIOD_LOCK_EVIDENCE_REQUIRED',
            'FINANCE_AND_DBA_EXPLICIT_SIGNOFF_REQUIRED',
            'STATIC_ROUTES_JOBS_SEEDERS_FALLBACK_INVENTORY_REQUIRES_OFFLINE_SCRIPT',
            'HISTORICAL_REFERENCES_MUST_BE_PRESERVED_IMMUTABLY',
        ];
        if ($foreignKeys) $blockers[] = 'LEGACY_DATABASE_FOREIGN_KEYS_STILL_PRESENT';
        if ($columns) $blockers[] = 'NON_FK_ACCOUNT_REFERENCE_COLUMNS_REQUIRE_CLASSIFICATION';
        foreach ($objects as $kind => $entry) {
            if ($entry['metadata_query'] !== 'COMPLETED_VISIBLE_OBJECTS_ONLY'
                || $entry['limit_reached'] || $entry['objects'])
                $blockers[] = 'DATABASE_'.$kind.'_DEPENDENCY_REVIEW_REQUIRED';
        }
        foreach ($canonical as $company => $coverage)
            if (!$coverage['count_match']) $blockers[] = 'I03_CANONICAL_COUNTS_NOT_VERIFIED:'.$company;
        foreach ($bridge as $company => $coverage)
            if (!$coverage['all_approved']) $blockers[] = 'I06_BRIDGE_NOT_FULLY_APPROVED:'.$company;
        return ['contract' => self::CONTRACT, 'mode' => 'LIVE_METADATA_READ_ONLY',
            'status' => self::STATUS, 'read_only' => true,
            'legacy_table' => self::LEGACY,
            'legacy_table_rows' => $this->legacyRowEstimate(),
            'foreign_key_count' => count($foreignKeys), 'foreign_keys' => $foreignKeys,
            'fk_index_coverage' => $this->fkIndexCoverage($foreignKeys),
            'possible_non_fk_account_columns' => $columns,
            'possible_non_fk_columns_capped' => count($columns) >= 500,
            'database_objects' => $objects, 'canonical_by_pt' => $canonical,
            'i06_crosswalk_by_pt' => $bridge,
            'combined_scope' => ['BKJB', 'MDMF'], 'apb_independent' => true,
            'blockers' => array_values(array_unique($blockers)),
            'actual_fk_row_counts_verified' => false,
            'posted_gl_balance_verified' => false,
            'backup_restore_verified' => false,
            'explicit_finance_dba_signoff' => false,
            'legacy_drop_allowed' => false, 'production_cutover_armed' => false,
            'sql_effect' => 'SELECT_ONLY', 'data_mutations' => 0,
            'schema_mutations' => 0, 'spatie_mutations' => 0,
            'android_mutations' => 0];
    }
}
