<?php

declare(strict_types=1);

namespace App\Services\ErpFixPostingPurchasing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only runtime inventory for a future V11-native General Posting / GL cutover. */
final class I02Hf02GlDependencyAuditService
{
    public const CONTRACT = 'ERP-FIX-POSTING-PURCHASING-I02-HF02';

    private const ESSENTIAL = [
        'finance_v11_company_coas', 'finance_chart_of_accounts',
        'finance_v11_i10_coa_gl_bridges', 'finance_pd_v2_policy_b_maps',
        'finance_general_postings', 'finance_posting_template_lines',
        'finance_journal_entries', 'finance_journal_entry_lines',
    ];

    public function inspect(string $companyFilter = 'ALL'): array
    {
        $companies = $companyFilter === 'ALL' ? ['BKJB', 'MDMF'] : [$companyFilter];
        $schema = [];
        foreach (self::ESSENTIAL as $table) {
            $schema[$table] = Schema::hasTable($table);
        }
        $missing = array_keys(array_filter($schema, static fn (bool $present): bool => !$present));
        $base = [
            'contract' => self::CONTRACT,
            'mode' => 'READ_ONLY', 'database_writes' => 0,
            'db_schema' => (string) DB::connection()->getDatabaseName(),
            'environment' => app()->environment(), 'companies' => $companies,
            'schema_presence' => $schema,
            'gp_drafts_created' => 0, 'gl_posted' => 0,
            'legacy_deleted' => 0, 'master_deleted' => 0,
        ];
        if ($missing !== []) {
            return $base + [
                'status' => 'SAFE_STOP_SCHEMA',
                'blockers' => array_map(static fn (string $table): string => 'MISSING_TABLE: '.$table, $missing),
                'warnings' => ['Jangan melakukan migrasi GL sebelum seluruh schema inti ditemukan.'],
            ];
        }

        $legacyFks = $this->foreignKeys('finance_chart_of_accounts');
        $v11Fks = $this->foreignKeys('finance_v11_company_coas');
        $journalAccountColumns = $this->columns('finance_journal_entry_lines',
            ['account_id', 'v11_coa_id', 'company_code', 'account_code']);
        $templateAccountColumns = $this->columns('finance_posting_template_lines',
            ['account_id', 'v11_coa_id']);
        $gpColumns = $this->columns('finance_general_postings', ['template_id', 'metadata']);
        $warnings = [];
        if ($legacyFks === []) {
            $warnings[] = 'Tidak ada FK legacy terbaca di information_schema; verifikasi privilege metadata SQL.';
        }

        $totals = [
            'legacy_coa_total' => DB::table('finance_chart_of_accounts')->count(),
            'legacy_coa_active_postable' => DB::table('finance_chart_of_accounts')
                ->where('is_active', true)->where('is_postable', true)->count(),
        ];
        foreach ($companies as $company) {
            $totals['v11_by_pt'][$company] = [
                'total' => DB::table('finance_v11_company_coas')->where('company_code', $company)->count(),
                'active_postable' => DB::table('finance_v11_company_coas')->where('company_code', $company)
                    ->where('is_active', true)->where('is_postable', true)->where('is_header', false)->count(),
            ];
            $expected = $company === 'BKJB' ? [523, 410] : [475, 362];
            $actual = $totals['v11_by_pt'][$company];
            if ($actual['total'] !== $expected[0] || $actual['active_postable'] !== $expected[1]) {
                $warnings[] = 'PT '.$company.' sudah berubah dari snapshot audit sebelumnya; perlu review CoA live.';
            }
        }

        $usage = [];
        foreach ($companies as $company) {
            $usage[$company] = [
                'general_postings_by_status' => $this->statusCounts('finance_general_postings', $company),
                'journal_entries_by_status' => $this->statusCounts('finance_journal_entries', $company),
                'journal_lines_by_status' => DB::table('finance_journal_entry_lines as l')
                    ->join('finance_journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
                    ->where('j.company_code', $company)
                    ->select('j.status')->selectRaw('COUNT(*) as row_count')
                    ->groupBy('j.status')->orderBy('j.status')
                    ->get()->map(static fn ($r): array => ['status' => (string) $r->status,
                        'rows' => (int) $r->row_count])->all(),
                'gp_with_v11_i10_metadata_marker' => DB::table('finance_general_postings')
                    ->where('company_code', $company)
                    ->where('metadata', 'like', '%"v11_i10"%')->count(),
                'v11_to_legacy_bridge_rows' => DB::table('finance_v11_i10_coa_gl_bridges')
                    ->where('company_code', $company)->count(),
                'v11_to_legacy_bridge_active' => DB::table('finance_v11_i10_coa_gl_bridges')
                    ->where('company_code', $company)->where('is_active', true)->count(),
            ];
        }

        $mappingRisks = DB::table('finance_pd_v2_policy_b_maps as m')
            ->leftJoin('finance_v11_company_coas as c', 'c.id', '=', 'm.v11_coa_id')
            ->whereIn('m.company_code', $companies)
            ->whereIn('m.role', ['AP_PO', 'PO_PREPAYMENT', 'PO_COST_OR_ASSET', 'RB_AP', 'RB_EXPENSE'])
            ->where('m.is_active', true)
            ->orderBy('m.company_code')->orderBy('m.role')->orderBy('m.category_code')
            ->limit(150)
            ->get(['m.company_code', 'm.role', 'm.category_code', 'm.revision',
                'c.company_code as coa_company', 'c.code as coa_code', 'c.name as coa_name',
                'c.account_type', 'c.is_active as coa_active', 'c.is_postable as coa_postable'])
            ->map(static function ($row): array {
                $name = mb_strtolower((string) ($row->coa_name ?? ''));
                $sensitive = in_array((string) $row->role,
                    ['PO_PREPAYMENT', 'PO_COST_OR_ASSET', 'RB_EXPENSE'], true);
                $bankLike = preg_match('/(^|\s)(bank|kas)(\s|$)|\bbca\b|\bbri\b|\bbni\b/iu', $name) === 1;
                return [
                    'company' => (string) $row->company_code,
                    'role' => (string) $row->role,
                    'category' => (string) ($row->category_code ?: 'ALL'),
                    'revision' => (int) $row->revision,
                    'coa_code' => $row->coa_code,
                    'coa_name' => $row->coa_name,
                    'account_type' => $row->account_type,
                    'coa_active_postable' => (bool) $row->coa_active && (bool) $row->coa_postable,
                    'wrong_pt' => (string) ($row->coa_company ?? '') !== (string) $row->company_code,
                    'bank_as_nonbank_role' => $sensitive && $bankLike,
                ];
            })->all();

        $riskCount = count(array_filter($mappingRisks, static fn (array $r): bool =>
            $r['wrong_pt'] || !$r['coa_active_postable'] || $r['bank_as_nonbank_role']));
        if (count($mappingRisks) >= 150) {
            $warnings[] = 'Inventory mapping mencapai batas 150; audit kategori lebih sempit sebelum HF03.';
        }
        if (count($legacyFks) >= 251 || count($v11Fks) >= 251) {
            $warnings[] = 'Inventory foreign key mencapai batas 251; hasil belum lengkap.';
        }

        $decisions = [
            'COA_V11_PT_IS_SOURCE_OF_TRUTH',
            'LEGACY_GL_SCHEMA_STILL_REFERENCED_BY_POSTING_AND_REPORTING',
            'DO_NOT_CREATE_BRIDGES_AS_PERMANENT_V11_NATIVE_GL_FIX',
            'PRESERVE_POSTED_JOURNALS_REVERSAL_LINEAGE_AND_LEGACY_READ_COMPATIBILITY',
            'PLAN_HF03_WITH_COMPANY_SCOPED_V11_JOURNAL_FK_AND_NATIVE_REPORTS',
        ];
        return $base + [
            'status' => 'AUDIT_COMPLETE_REFACTOR_REQUIRED',
            'runtime_schema' => [
                'journal_line_columns' => $journalAccountColumns,
                'posting_template_columns' => $templateAccountColumns,
                'general_posting_columns' => $gpColumns,
                'legacy_coa_fk_count' => count($legacyFks),
                'legacy_coa_foreign_keys' => $legacyFks,
                'v11_coa_fk_count' => count($v11Fks),
                'v11_coa_foreign_keys' => $v11Fks,
            ],
            'totals' => $totals, 'usage' => $usage,
            'purchasing_reimburse_mapping_risk_count' => $riskCount,
            'purchasing_reimburse_mapping_inventory' => $mappingRisks,
            'decisions' => $decisions,
            'warnings' => $warnings,
            'next_step' => 'Jangan apply I02-HF01. Audit HF02 adalah dasar rancangan I02-HF03 native V11 GL tanpa menulis database.',
        ];
    }

    private function statusCounts(string $table, string $company): array
    {
        return DB::table($table)->where('company_code', $company)
            ->select('status')->selectRaw('COUNT(*) as row_count')
            ->groupBy('status')->orderBy('status')->get()
            ->map(static fn ($r): array => ['status' => (string) $r->status,
                'rows' => (int) $r->row_count])->all();
    }

    /** MySQL/MariaDB system-catalog SELECT only. No DDL and no table writes. */
    private function foreignKeys(string $referencedTable): array
    {
        return DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', (string) DB::connection()->getDatabaseName())
            ->where('REFERENCED_TABLE_NAME', $referencedTable)
            ->orderBy('TABLE_NAME')->orderBy('COLUMN_NAME')
            ->limit(251)
            ->get(['TABLE_NAME', 'COLUMN_NAME', 'CONSTRAINT_NAME',
                'REFERENCED_COLUMN_NAME'])
            ->map(static fn ($r): array => [
                'table' => (string) $r->TABLE_NAME,
                'column' => (string) $r->COLUMN_NAME,
                'constraint' => (string) $r->CONSTRAINT_NAME,
                'references' => $referencedTable.'.'.(string) $r->REFERENCED_COLUMN_NAME,
            ])->all();
    }

    /** Relevant SQL column shape, including NOT NULL legacy pointers. */
    private function columns(string $table, array $names): array
    {
        return DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', (string) DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->whereIn('COLUMN_NAME', $names)
            ->orderBy('ORDINAL_POSITION')
            ->get(['COLUMN_NAME', 'COLUMN_TYPE', 'IS_NULLABLE', 'COLUMN_DEFAULT'])
            ->map(static fn ($r): array => [
                'column' => (string) $r->COLUMN_NAME,
                'type' => (string) $r->COLUMN_TYPE,
                'nullable' => strtoupper((string) $r->IS_NULLABLE) === 'YES',
                'default' => $r->COLUMN_DEFAULT,
            ])->all();
    }
}
