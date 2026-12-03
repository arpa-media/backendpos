<?php

namespace App\Services\ErpCoaFinanceV1;

use App\Services\ErpV11\I08CompanyCoaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * I03 append-only canonical CoA staging master.  Deliberately does NOT write to
 * finance_v11_company_coas, finance_chart_of_accounts, mappings or journals.
 * Finance posting cutover belongs to the later, independently gated I06.
 */
final class I03CanonicalCoaService
{
    public const CONTRACT = 'ERP-COA-FINANCE-V1-I03';
    public const WORKBOOK_SHA256 = '340c1824762bc5b1927bff8ad720ab745320def37be706004a39177eb2e9653b';
    public const EXPECTED = ['BKJB' => 523, 'MDMF' => 475, 'APB' => 415];
    public const MASTER = 'finance_v1_i03_company_coas';
    public const BATCHES = 'finance_v1_i03_import_batches';

    public function source(): array
    {
        $path = database_path('data/erp_coa_finance_v1_i03_canonical_source.json');
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('I03 canonical source JSON is missing. Apply standalone I03 ZIP first.');
        }
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data) || (int) ($data['schema_version'] ?? 0) !== 1
            || ($data['workbook_sha256'] ?? '') !== self::WORKBOOK_SHA256
            || array_keys($data['companies'] ?? []) !== array_keys(self::EXPECTED)) {
            throw new RuntimeException('I03 canonical source signature/company order mismatch; stop without writes.');
        }
        return $data;
    }

    /** Use V11's established type and hierarchy rules without touching its old source. */
    public function build(string $company): array
    {
        if (! array_key_exists($company, self::EXPECTED)) {
            throw new RuntimeException('Invalid company; use BKJB, MDMF or APB.');
        }
        $source = $this->source();
        $built = app(I08CompanyCoaService::class)->build($source, $company, [], 'hierarchy');
        $errors = $built['errors'];
        $expected = self::EXPECTED[$company];
        if (count($built['rows']) !== $expected) {
            $errors[] = "ACCOUNT_COUNT_MISMATCH {$company}: {$expected} expected";
        }
        $sourceByRow = [];
        foreach ($source['companies'][$company]['accounts'] as $original) {
            $key = (int) ($original['source_row'] ?? 0);
            if ($key <= 0 || isset($sourceByRow[$key])) {
                $errors[] = "INVALID_SOURCE_ROW {$company}/{$key}";
            }
            $sourceByRow[$key] = $original;
        }
        $seen = [];
        $rows = [];
        foreach ($built['rows'] as $row) {
            $sourceRow = (int) $row['source_row'];
            $raw = $sourceByRow[$sourceRow] ?? [];
            if (($raw['name_hierarchy'] ?? '') !== $row['name']) {
                $errors[] = "NAME_POLICY_NOT_HIERARCHY {$company}/{$sourceRow}";
            }
            $row['subsection'] = $raw['subsection'] ?? null;
            $row['name_policy'] = 'hierarchy';
            $row['workbook_sha256'] = self::WORKBOOK_SHA256;
            $rows[] = $row;
            $seen[$row['code']] = true;
        }
        $headings = count(array_filter($rows, static fn (array $r): bool => (bool) $r['is_header']));
        $postable = count(array_filter($rows, static fn (array $r): bool => (bool) $r['is_postable']));
        if ($headings !== 113 || $postable !== $expected - 113) {
            $errors[] = "HEADER_POSTABLE_COUNT_MISMATCH {$company}";
        }
        // Source code changes approved by Finance on 2026-11-18.  The prior
        // V11 source must NEVER be remapped globally by old account code.
        $pelengkapRows = ['BKJB' => [190, 191, 192], 'MDMF' => [150, 151, 152], 'APB' => [100, 101, 102]];
        foreach ($pelengkapRows[$company] as $offset => $sourceRow) {
            $expectedCode = '105030'.($offset + 1);
            if (($sourceByRow[$sourceRow]['code'] ?? '') !== $expectedCode) {
                $errors[] = "PELENGKAP_APPROVED_SOURCE_MISMATCH {$company}/{$sourceRow}";
            }
        }
        return [
            'company' => $company, 'rows' => $rows, 'count' => count($rows),
            'headers' => $headings, 'postable' => $postable,
            'errors' => array_values(array_unique($errors)),
            'warnings' => $built['warnings'],
            'mirror_differences_ignored' => (int) $built['mirror_conflict_count'],
        ];
    }

    public function builds(string $company): array
    {
        $selected = $company === 'ALL' ? array_keys(self::EXPECTED) : [$company];
        return array_map(fn (string $c): array => $this->build($c), $selected);
    }

    public function schemaCheck(): array
    {
        $required = ['finance_companies', self::MASTER, self::BATCHES,
            'finance_v11_company_coas', 'finance_chart_of_accounts'];
        $presence = [];
        foreach ($required as $table) $presence[$table] = Schema::hasTable($table);
        return $presence;
    }

    private function schemaColumnErrors(): array
    {
        $required = [
            self::MASTER => ['id', 'company_code', 'code', 'name', 'account_type', 'normal_balance',
                'parent_account_id', 'level_no', 'is_header', 'is_postable', 'is_active',
                'account_group', 'sub_group', 'cash_flow_category', 'detail_account', 'section',
                'subsection', 'source_row', 'name_policy', 'workbook_sha256', 'import_batch_id'],
            self::BATCHES => ['id', 'company_code', 'workbook_sha256', 'name_policy', 'operator',
                'backup_reference', 'restore_reference', 'live_probe_reference', 'account_count', 'status'],
        ];
        $errors = [];
        foreach ($required as $table => $columns) {
            if (! Schema::hasTable($table)) continue;
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) $errors[] = 'MISSING_COLUMN '.$table.'.'.$column;
            }
        }
        return $errors;
    }

    public function preview(array $builds, bool $withDb): array
    {
        $sourceErrors = [];
        $companies = [];
        foreach ($builds as $build) {
            $sourceErrors = array_merge($sourceErrors, $build['errors']);
            $companies[$build['company']] = [
                'accounts' => $build['count'], 'headers' => $build['headers'],
                'postable' => $build['postable'], 'source_errors' => $build['errors'],
                'source_notices' => count($build['warnings']),
                'apb_mirror_names_ignored' => $build['mirror_differences_ignored'],
            ];
        }
        $report = [
            'contract' => self::CONTRACT, 'mode' => 'READ_ONLY',
            'source_sha256' => self::WORKBOOK_SHA256,
            'policy' => ['BKJB' => 'hierarchy', 'MDMF' => 'hierarchy', 'APB' => 'apb_own_hierarchy'],
            'report_combination' => ['BKJB', 'MDMF'], 'apb_report_separate' => true,
            'companies' => $companies, 'database_checked' => $withDb,
            'legacy_tables_mutated' => false,
        ];
        if (! $withDb) {
            $report['status'] = $sourceErrors ? 'BLOCKED_SOURCE' : 'SOURCE_OK_DB_NOT_CHECKED';
            return $report;
        }
        $tables = $this->schemaCheck();
        $report['tables'] = $tables;
        $blockers = $sourceErrors;
        foreach ($tables as $table => $present) {
            if (! $present) $blockers[] = 'TABLE_MISSING '.$table;
        }
        $blockers = array_merge($blockers, $this->schemaColumnErrors());
        if ($tables['finance_v11_company_coas']) {
            // Indexed, bounded master data only. Never scan the 40GB journal ledger.
            foreach ($builds as $build) {
                $company = $build['company'];
                $summary = DB::table('finance_v11_company_coas')->where('company_code', $company)
                    ->select('workbook_sha256')->selectRaw('COUNT(*) as total')
                    ->groupBy('workbook_sha256')->get();
                $companies[$company]['existing_v11_master_versions'] = $summary->map(
                    static fn ($r): array => ['workbook_sha256' => (string) $r->workbook_sha256, 'accounts' => (int) $r->total]
                )->all();
            }
        }
        if (DB::getDriverName() === 'mysql') {
            // FK metadata query is tiny and read-only. No COUNT of posted entries.
            $fk = DB::table('information_schema.KEY_COLUMN_USAGE')
                ->where('REFERENCED_TABLE_SCHEMA', DB::getDatabaseName())
                ->whereIn('REFERENCED_TABLE_NAME', ['finance_chart_of_accounts', 'finance_v11_company_coas'])
                ->select(['TABLE_NAME', 'COLUMN_NAME', 'REFERENCED_TABLE_NAME'])->get();
            $report['live_fk_references'] = $fk->map(static fn ($r): array => [
                'table' => (string) $r->TABLE_NAME, 'column' => (string) $r->COLUMN_NAME,
                'target' => (string) $r->REFERENCED_TABLE_NAME,
            ])->all();
            $report['live_fk_reference_count'] = $fk->count();
        } else {
            $report['live_fk_references'] = 'NOT_CHECKED_NON_MYSQL_CONNECTION';
        }
        if ($blockers === []) {
            foreach ($builds as $build) {
                $company = $build['company'];
                $existing = DB::table(self::MASTER)->where('company_code', $company)->get();
                $diffs = $existing->isEmpty() ? [] : $this->differences($existing->all(), $build['rows']);
                $companies[$company]['current_canonical_count'] = $existing->count();
                $companies[$company]['current_canonical_state'] = $existing->isEmpty()
                    ? 'EMPTY' : ($diffs === [] ? 'MATCHES_SOURCE' : 'CONFLICT');
                $companies[$company]['current_canonical_diff_sample'] = array_slice($diffs, 0, 8);
                if ($diffs !== []) $blockers[] = 'EXISTING_CANONICAL_CONFLICT '.$company;
                $active = DB::table('finance_companies')->where('code', $company)->where('is_active', true)->exists();
                if (! $active) $blockers[] = 'FINANCE_COMPANY_INACTIVE '.$company;
            }
        }
        $report['companies'] = $companies;
        $report['blockers'] = $blockers;
        $report['status'] = $blockers === [] ? 'READY_FOR_OPERATOR_ATTESTATIONS' : 'BLOCKED';
        return $report;
    }

    public function import(array $builds, string $operator, string $backup, string $restore, string $dbProbe): array
    {
        foreach (['operator' => $operator, 'backup_ref' => $backup, 'restore_ref' => $restore, 'db_probe_ref' => $dbProbe] as $key => $value) {
            if ($value === '' || strlen($value) > 120) throw new RuntimeException("Missing/invalid {$key} (1-120 characters).");
        }
        $report = $this->preview($builds, true);
        if ($report['status'] !== 'READY_FOR_OPERATOR_ATTESTATIONS') {
            throw new RuntimeException('I03 preflight BLOCKED; correct source/schema/current master before --import.');
        }
        return DB::transaction(function () use ($builds, $operator, $backup, $restore, $dbProbe): array {
            $results = [];
            foreach ($builds as $build) {
                $company = $build['company'];
                // Serialize importers through an existing company row, including
                // the EMPTY→INSERT race where row-level master locks do not exist.
                $companyRow = DB::table('finance_companies')->where('code', $company)->lockForUpdate()->first();
                if (! $companyRow || ! $companyRow->is_active) {
                    throw new RuntimeException('Company absent/inactive while locking: '.$company);
                }
                $existing = DB::table(self::MASTER)->where('company_code', $company)->lockForUpdate()->get();
                if ($existing->isNotEmpty()) {
                    $diff = $this->differences($existing->all(), $build['rows']);
                    if ($diff !== []) {
                        throw new RuntimeException('Existing canonical master differs for '.$company.'; no overwrites. '.implode('; ', array_slice($diff, 0, 3)));
                    }
                    $results[$company] = ['status' => 'SKIPPED_IDENTICAL', 'accounts' => $existing->count()];
                    continue;
                }
                $now = now();
                $batchId = (string) Str::ulid();
                DB::table(self::BATCHES)->insert([
                    'id' => $batchId, 'company_code' => $company,
                    'workbook_sha256' => self::WORKBOOK_SHA256, 'name_policy' => 'hierarchy',
                    'operator' => $operator, 'backup_reference' => $backup,
                    'restore_reference' => $restore, 'live_probe_reference' => $dbProbe,
                    'account_count' => count($build['rows']), 'status' => 'COMMITTED',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $byCode = [];
                foreach ($build['rows'] as $r) $byCode[$r['code']] = (string) Str::ulid();
                $inserts = [];
                foreach ($build['rows'] as $r) {
                    $row = $r;
                    unset($row['parent_code']);
                    $row['id'] = $byCode[$r['code']];
                    $row['parent_account_id'] = $r['parent_code'] === null ? null : ($byCode[$r['parent_code']] ?? null);
                    if ($r['parent_code'] !== null && $row['parent_account_id'] === null) {
                        throw new RuntimeException('Parent not found at import '.$company.'/'.$r['code']);
                    }
                    $row['import_batch_id'] = $batchId;
                    $row['created_at'] = $now;
                    $row['updated_at'] = $now;
                    $inserts[] = $row;
                }
                // Referenced parent IDs must exist before child FK insertion.
                usort($inserts, static fn (array $a, array $b): int => strlen($a['code']) <=> strlen($b['code'])
                    ?: $a['source_row'] <=> $b['source_row']);
                foreach (array_chunk($inserts, 70) as $chunk) DB::table(self::MASTER)->insert($chunk);
                $results[$company] = ['status' => 'IMPORTED', 'accounts' => count($inserts), 'batch_id' => $batchId];
            }
            return $results;
        }, 1);
    }

    public function verify(array $builds): array
    {
        $tables = $this->schemaCheck();
        if (in_array(false, $tables, true)) throw new RuntimeException('Missing I03/V11 baseline tables; check migrate:status.');
        if ($errors = $this->schemaColumnErrors()) {
            throw new RuntimeException('I03 table schema differs: '.implode('; ', array_slice($errors, 0, 5)));
        }
        $results = [];
        foreach ($builds as $build) {
            if ($build['errors'] !== []) throw new RuntimeException('Invalid source '.$build['company']);
            $existing = DB::table(self::MASTER)->where('company_code', $build['company'])->get();
            $diff = $this->differences($existing->all(), $build['rows']);
            $results[$build['company']] = [
                'status' => $diff === [] ? 'PASS' : 'FAIL',
                'accounts' => $existing->count(), 'differences' => array_slice($diff, 0, 20),
            ];
        }
        return $results;
    }

    private function differences(array $existing, array $expected): array
    {
        $errors = [];
        $byCode = [];
        $idToCode = [];
        foreach ($existing as $r) {
            if (isset($byCode[(string) $r->code])) $errors[] = 'DUPLICATE '.$r->code;
            $byCode[(string) $r->code] = $r;
            $idToCode[(string) $r->id] = (string) $r->code;
        }
        if (count($existing) !== count($expected)) {
            $errors[] = 'ACCOUNT_COUNT expected='.count($expected).' actual='.count($existing);
        }
        foreach ($expected as $r) {
            $code = $r['code'];
            $actual = $byCode[$code] ?? null;
            if (! $actual) { $errors[] = 'MISSING '.$code; continue; }
            foreach (['name','account_type','normal_balance','is_header','is_postable','is_active',
                'level_no','account_group','sub_group','cash_flow_category','detail_account',
                'section','subsection','source_row','name_policy','workbook_sha256'] as $field) {
                if (in_array($field, ['is_header','is_postable','is_active'], true)) {
                    // PDO MySQL TINYINT(1) returns 0/1 or '0'/'1'; source rows are PHP bool.
                    // Strict canonical 0/1 validation avoids false != '0' false-positives.
                    $stored = $actual->$field ?? null;
                    $source = $r[$field] ?? null;
                    $same = in_array($stored, [0, 1, '0', '1', true, false], true)
                        && is_bool($source) && (int) $stored === (int) $source;
                } else {
                    $same = (string) ($actual->$field ?? '') === (string) ($r[$field] ?? '');
                }
                if (! $same) $errors[] = 'DIFFERENT '.$code.'/'.$field;
            }
            $parent = $actual->parent_account_id === null ? null : ($idToCode[(string) $actual->parent_account_id] ?? 'ORPHAN');
            if ($parent !== $r['parent_code']) $errors[] = 'DIFFERENT '.$code.'/parent';
        }
        return $errors;
    }
}
