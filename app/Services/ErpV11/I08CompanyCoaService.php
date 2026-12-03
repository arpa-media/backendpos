<?php

namespace App\Services\ErpV11;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * ERP V11 I08: separate, company-qualified CoA master, NOT a replacement for
 * existing finance_chart_of_accounts. Posting will move to this master in I09/I10.
 * Pure build() is database-free and is always run before any import transaction.
 */
final class I08CompanyCoaService
{
    public const COMPANIES = ['BKJB', 'MDMF', 'APB'];

    private const TYPE_MAP = [
        'Aset' => 'ASSET',
        'Kewajiban' => 'LIABILITY',
        'Ekuitas' => 'EQUITY',
        'Revenue' => 'REVENUE',
        'CoGS' => 'COGS',
        'Biaya' => 'EXPENSE',
        'Biaya Lain-lain' => 'OTHER_EXPENSE',
        'Pendapatan Lain-lain' => 'OTHER_INCOME',
        'Biaya Produksi' => 'EXPENSE',
        'Biaya Administrasi & Umum' => 'EXPENSE',
    ];

    public function source(): array
    {
        $path = database_path('data/erp_v11_i08_coa_source.json');
        if (! is_file($path)) {
            throw new RuntimeException('I08 bundled CoA workbook snapshot not found: '.$path);
        }
        $result = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($result) || (int) ($result['schema_version'] ?? 0) !== 1) {
            throw new RuntimeException('I08 workbook snapshot schema invalid.');
        }
        if (! preg_match('/^[a-f0-9]{64}$/', (string) ($result['workbook_sha256'] ?? ''))) {
            throw new RuntimeException('I08 workbook fingerprint invalid.');
        }
        if (array_keys($result['companies'] ?? []) !== self::COMPANIES) {
            throw new RuntimeException('I08 company catalogue must contain BKJB, MDMF, APB in order.');
        }
        return $result;
    }

    public function resolutions(?string $path, string $workbookSha): array
    {
        if ($path === null || trim($path) === '') {
            return ['companies' => [], 'sha256' => null];
        }
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Resolution JSON not found/readable: '.$path);
        }
        $raw = (string) file_get_contents($path);
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ($data['workbook_sha256'] ?? '') !== $workbookSha) {
            throw new RuntimeException('Resolution file workbook SHA256 mismatch. Preventing stale code corrections.');
        }
        foreach (array_keys($data['companies'] ?? []) as $company) {
            if (! in_array($company, self::COMPANIES, true)) {
                throw new RuntimeException('Unknown company in resolutions: '.$company);
            }
        }
        return ['companies' => $data['companies'] ?? [], 'sha256' => hash('sha256', $raw)];
    }

    /** @return array{company:string,rows:array,errors:array,warnings:array,duplicate_count:int,mirror_conflict_count:int} */
    public function build(array $source, string $company, array $resolved = [], ?string $apbNameSource = null): array
    {
        if (! in_array($company, self::COMPANIES, true)) {
            throw new RuntimeException('Unknown PT: '.$company);
        }
        if ($apbNameSource !== null && ! in_array($apbNameSource, ['hierarchy', 'mirror'], true)) {
            throw new RuntimeException('APB name policy must be hierarchy or mirror.');
        }
        $raw = $source['companies'][$company]['accounts'] ?? [];
        $errors = [];
        $warnings = [];
        $byOriginalCode = [];
        $rowIndex = [];
        foreach ($raw as $r) {
            $code = (string) ($r['code'] ?? '');
            $line = (int) ($r['source_row'] ?? 0);
            $byOriginalCode[$code][] = $line;
            $rowIndex[(string) $line] = $r;
        }
        $duplicateRows = [];
        $duplicateCount = 0;
        foreach ($byOriginalCode as $code => $positions) {
            if (count($positions) < 2) continue;
            $duplicateCount++;
            $duplicateRows = array_merge($duplicateRows, $positions);
            $warnings[] = "DUPLICATE_SOURCE_CODE {$company}/{$code}: Excel rows ".implode(', ', $positions);
        }
        $duplicateRows = array_map('strval', $duplicateRows);
        foreach (array_keys($resolved) as $line) {
            if (! in_array((string) $line, $duplicateRows, true)) {
                $errors[] = "Resolution row {$company}/{$line} is not part of a duplicate source-code group.";
            }
        }

        $rows = [];
        $taken = [];
        $mirrorConflicts = 0;
        foreach ($raw as $r) {
            $line = (int) $r['source_row'];
            $lineKey = (string) $line;
            $code = (string) $r['code'];
            if (array_key_exists($lineKey, $resolved)) {
                $fix = $resolved[$lineKey];
                if (! is_array($fix) || ! isset($fix['code']) || ! is_string($fix['code'])
                    || ! preg_match('/^[0-9]{1,32}$/D', $fix['code'])) {
                    $errors[] = "Invalid resolution for {$company}/row {$line}; expected {\"code\":\"digits\"}.";
                } else {
                    $code = $fix['code'];
                }
            }
            if (! preg_match('/^[0-9]{1,32}$/D', $code)) {
                $errors[] = "Invalid account code at {$company}/row {$line}.";
            }
            if (isset($taken[$code])) {
                $errors[] = "DUPLICATE_ACCOUNT_CODE {$company}/{$code}: rows {$taken[$code]} and {$line}.";
            } else {
                $taken[$code] = $line;
            }
            $hierarchyName = trim((string) ($r['name_hierarchy'] ?? ''));
            $mirrorName = trim((string) ($r['name_mirror'] ?? ''));
            $name = $hierarchyName;
            if ($company === 'APB' && $mirrorName !== '' && $mirrorName !== $hierarchyName) {
                $mirrorConflicts++;
                $warnings[] = "APB_NAME_DIFFERENCE row {$line}/{$code}: hierarchy=\"{$hierarchyName}\", mirror=\"{$mirrorName}\"";
                if ($apbNameSource === null) {
                    $errors[] = "APB_NAME_POLICY_REQUIRED row {$line}: specify --apb-name-source=hierarchy or mirror.";
                } elseif ($apbNameSource === 'mirror') {
                    $name = $mirrorName;
                }
            }
            if ($name === '' || strlen($name) > 180) {
                $errors[] = "Invalid account name at {$company}/row {$line}.";
            }
            $group = trim((string) ($r['account_group'] ?? ''));
            $section = trim((string) ($r['section'] ?? ''));
            $accountType = self::TYPE_MAP[$group] ?? self::TYPE_MAP[$section] ?? null;
            if ($accountType === null) {
                $errors[] = "ACCOUNT_TYPE_UNMAPPED {$company}/row {$line}: group=\"{$group}\", section=\"{$section}\".";
            }
            $normal = $r['normal_balance'] ?? null;
            if ($normal !== null && ! in_array($normal, ['DEBIT', 'CREDIT'], true)) {
                $errors[] = "INVALID_NORMAL_BALANCE {$company}/row {$line}.";
            }
            $isHeader = ($r['hierarchy_column'] ?? '') !== 'F';
            if (! $isHeader && $normal === null) {
                $errors[] = "POSTABLE_WITHOUT_NORMAL_BALANCE {$company}/row {$line}.";
            }
            $activeRaw = strtolower(trim((string) ($r['active_cell'] ?? '')));
            $isActive = match ($activeRaw) {
                '', '1', 'true', 'yes', 'ya', 'aktif', 'active' => true, // explicit I08 import policy: blank -> active
                '0', 'false', 'no', 'tidak', 'nonaktif', 'inactive' => false,
                default => null,
            };
            if ($isActive === null) {
                $errors[] = "UNKNOWN_ACTIVE_FLAG {$company}/row {$line}: ".$activeRaw;
            }
            $rows[] = [
                'company_code' => $company,
                'code' => $code,
                'name' => $name,
                'account_type' => $accountType,
                'normal_balance' => $normal,
                'parent_code' => null,
                'is_header' => $isHeader,
                'is_postable' => ! $isHeader,
                'is_active' => $isActive ?? false,
                'level_no' => match (strlen($code)) { 1, 2, 3 => 1, 4, 5 => 2, default => 3 },
                'account_group' => $group ?: null,
                'sub_group' => $r['sub_group'] ?? null,
                'cash_flow_category' => $r['cash_flow_category'] ?? null,
                'detail_account' => $r['detail_account'] ?? null,
                'section' => $section ?: null,
                'source_row' => $line,
            ];
        }
        // Parent must be an earlier, qualified account in the SAME PT. Keep real
        // account codes unchanged; duplicate remapping must restore hierarchy.
        $seen = [];
        foreach ($rows as &$row) {
            $code = $row['code'];
            $parent = null;
            for ($len = strlen($code) - 1; $len > 0; $len--) {
                $prefix = substr($code, 0, $len);
                if (isset($seen[$prefix])) { $parent = $prefix; break; }
            }
            $row['parent_code'] = $parent;
            if ($parent !== null && ! $seen[$parent]['is_header']) {
                $errors[] = "PARENT_NOT_HEADER {$company}/{$code}: account {$parent} is postable.";
            }
            if ($parent !== null && ! str_starts_with($code, $parent)) {
                $errors[] = "INVALID_PARENT {$company}/{$code}.";
            }
            $seen[$code] = $row;
        }
        unset($row);
        // Reject leaf accounts with descendants; infer postability based on actual
        // hierarchy, never from Excel's incomplete Detail Account column.
        foreach ($rows as &$row) {
            if (! $row['is_header']) {
                foreach ($rows as $candidate) {
                    if ($candidate['parent_code'] === $row['code'] && $candidate['code'] !== $row['code']) {
                        $errors[] = "LEAF_HAS_CHILDREN {$company}/{$row['code']}.";
                        break;
                    }
                }
            }
        }
        unset($row);
        return ['company' => $company, 'rows' => $rows, 'errors' => array_values(array_unique($errors)),
            'warnings' => $warnings, 'duplicate_count' => $duplicateCount,
            'mirror_conflict_count' => $mirrorConflicts];
    }

    /** All selected companies preflight before opening one all-or-nothing transaction. */
    public function importMany(array $builds, array $source, ?string $resolutionsSha, string $operator, ?string $apbNameSource): array
    {
        foreach ($builds as $build) {
            if ($build['errors'] !== []) {
                throw new RuntimeException('Import blocked by '.count($build['errors']).' validation errors in '.$build['company']);
            }
        }
        if (trim($operator) === '' || strlen($operator) > 120) {
            throw new RuntimeException('Import requires a real --operator= identifier (max 120 characters).');
        }
        if (! Schema::hasTable('finance_v11_company_coas') || ! Schema::hasTable('finance_v11_coa_import_batches')) {
            throw new RuntimeException('Run php artisan migrate --force for I08 first.');
        }
        foreach ($builds as $build) {
            $active = DB::table('finance_companies')->where('code', $build['company'])->where('is_active', true)->exists();
            if (! $active) throw new RuntimeException('Company not active in finance_companies: '.$build['company']);
        }
        return DB::transaction(function () use ($builds, $source, $resolutionsSha, $operator, $apbNameSource): array {
            $out = [];
            foreach ($builds as $build) {
                $company = $build['company'];
                $existing = DB::table('finance_v11_company_coas')->where('company_code', $company)->lockForUpdate()->get();
                if ($existing->isNotEmpty()) {
                    $validation = $this->compareRows($existing->all(), $build['rows'], (string) $source['workbook_sha256']);
                    if ($validation !== []) {
                        throw new RuntimeException('Company '.$company.' already has a different/partial V11 CoA. Refusing overwrite: '.implode('; ', array_slice($validation, 0, 3)));
                    }
                    $out[$company] = 'SKIPPED_ALREADY_IMPORTED';
                    continue;
                }
                $now = now();
                $batchId = (string) Str::ulid();
                DB::table('finance_v11_coa_import_batches')->insert([
                    'id' => $batchId, 'company_code' => $company,
                    'workbook_sha256' => $source['workbook_sha256'],
                    'resolution_sha256' => $resolutionsSha,
                    'name_policy' => $company === 'APB' ? (string) $apbNameSource : 'hierarchy',
                    'operator' => $operator, 'account_count' => count($build['rows']),
                    'status' => 'COMMITTED', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $byCode = [];
                foreach ($build['rows'] as $r) $byCode[$r['code']] = (string) Str::ulid();
                $insert = [];
                foreach ($build['rows'] as $r) {
                    $row = $r;
                    unset($row['parent_code']);
                    $row += ['id' => $byCode[$r['code']],
                             'parent_account_id' => $r['parent_code'] !== null ? ($byCode[$r['parent_code']] ?? null) : null,
                             'workbook_sha256' => $source['workbook_sha256'],
                             'import_batch_id' => $batchId, 'created_at' => $now, 'updated_at' => $now];
                    $insert[] = $row;
                }
                foreach (array_chunk($insert, 75) as $chunk) {
                    DB::table('finance_v11_company_coas')->insert($chunk);
                }
                $out[$company] = 'IMPORTED '.count($insert).' ACCOUNTS';
            }
            return $out;
        }, 3);
    }

    public function verify(array $builds, array $source): array
    {
        if (! Schema::hasTable('finance_v11_company_coas')) {
            throw new RuntimeException('V11 I08 migration not installed.');
        }
        $out = [];
        foreach ($builds as $build) {
            if ($build['errors'] !== []) throw new RuntimeException('Cannot verify an invalid import plan for '.$build['company']);
            $dbRows = DB::table('finance_v11_company_coas')->where('company_code', $build['company'])->get();
            $differences = $this->compareRows($dbRows->all(), $build['rows'], (string) $source['workbook_sha256']);
            $out[$build['company']] = ['status' => $differences ? 'FAIL' : 'PASS',
                'count' => $dbRows->count(), 'differences' => $differences];
        }
        return $out;
    }

    /** Compare content + parent FK without depending on DB IDs generated at import. */
    private function compareRows(array $existing, array $expected, string $sha): array
    {
        $actual = [];
        foreach ($existing as $r) $actual[(string) $r->code] = $r;
        $idToCode = [];
        foreach ($existing as $r) $idToCode[(string) $r->id] = (string) $r->code;
        $diff = [];
        if (count($existing) !== count($expected)) $diff[] = 'ACCOUNT_COUNT_MISMATCH expected '.count($expected).' got '.count($existing);
        foreach ($expected as $r) {
            $e = $actual[$r['code']] ?? null;
            if (! $e) { $diff[] = 'MISSING_CODE '.$r['code']; continue; }
            foreach (['name','account_type','normal_balance','is_header','is_postable','is_active','source_row'] as $key) {
                if (in_array($key, ['is_header','is_postable','is_active'], true)) {
                    // I12-HF04-HF01: MySQL tinyint(1) 0/1 vs PHP expected bool false/true.
                    // In PHP (string)false === '', not '0'. Preserve strict 0/1 validation.
                    $dbFlag = $e->$key ?? null;
                    $sourceFlag = $r[$key] ?? null;
                    $isDbFlag = is_bool($dbFlag) || in_array($dbFlag, [0, 1, '0', '1'], true);
                    if (! $isDbFlag || ! is_bool($sourceFlag) || (bool) $dbFlag !== $sourceFlag) {
                        $diff[] = 'DIFFERENT '.$r['code'].'/'.$key;
                    }
                    continue;
                }
                if ((string) ($e->$key ?? '') !== (string) ($r[$key] ?? '')) $diff[] = 'DIFFERENT '.$r['code'].'/'.$key;
            }
            $parentCode = $e->parent_account_id ? ($idToCode[(string) $e->parent_account_id] ?? 'UNKNOWN') : null;
            if ($parentCode !== $r['parent_code']) $diff[] = 'DIFFERENT '.$r['code'].'/parent';
            if ((string) $e->workbook_sha256 !== $sha) $diff[] = 'DIFFERENT '.$r['code'].'/source';
        }
        return $diff;
    }
}
