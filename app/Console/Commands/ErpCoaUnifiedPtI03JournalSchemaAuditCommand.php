<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only readiness audit; importantly, no command or endpoint can post GL.
 */
final class ErpCoaUnifiedPtI03JournalSchemaAuditCommand extends Command
{
    protected $signature = 'erp-coa:pt-journal-audit {--company=ALL : BKJB, MDMF, APB or ALL} {--json}';
    protected $description = 'Read-only readiness of company journal schema and CoA imports per PT';

    private const MASTER = 'finance_v11_company_coas';
    private const EXPECTED = ['BKJB' => ['all' => 523, 'postable' => 410],
                              'MDMF' => ['all' => 475, 'postable' => 362],
                              'APB' => ['all' => 415, 'postable' => 302]];

    public function handle(): int
    {
        $selected = strtoupper(trim((string) $this->option('company')));
        if ($selected !== 'ALL' && !array_key_exists($selected, self::EXPECTED)) {
            $this->error('Gunakan --company=BKJB, MDMF, APB atau ALL.');
            return self::FAILURE;
        }
        $companies = $selected === 'ALL' ? array_keys(self::EXPECTED) : [$selected];
        $tables = [self::MASTER, 'finance_companies', 'finance_pt_journal_entries',
                   'finance_pt_journal_lines', 'finance_journal_entries', 'finance_journal_entry_lines'];
        $presence = [];
        foreach ($tables as $table) $presence[$table] = Schema::hasTable($table);
        $schemaReady = !in_array(false, $presence, true)
            && Schema::hasIndex(self::MASTER, 'ptj_i03_company_coa_pair_uq')
            && Schema::hasIndex('finance_pt_journal_entries', 'ptj_i03_entry_company_id_uq')
            && Schema::hasIndex('finance_pt_journal_lines', 'ptj_i03_line_no_uq');

        $companyData = [];
        foreach ($companies as $company) {
            $expected = self::EXPECTED[$company];
            $all = $presence[self::MASTER] ? DB::table(self::MASTER)->where('company_code', $company)->count() : 0;
            $postable = $presence[self::MASTER] ? DB::table(self::MASTER)->where('company_code', $company)
                ->where('is_active', true)->where('is_header', false)->where('is_postable', true)->count() : 0;
            $ready = $all === $expected['all'] && $postable === $expected['postable'];
            $companyData[$company] = [
                'master_accounts' => $all,
                'postable_accounts' => $postable,
                'expected_master_accounts' => $expected['all'],
                'expected_postable_accounts' => $expected['postable'],
                'master_import_ready' => $ready,
                'new_journal_entries' => $presence['finance_pt_journal_entries']
                    ? DB::table('finance_pt_journal_entries')->where('company_code', $company)->count() : null,
            ];
        }

        $missing = array_keys(array_filter($presence, static fn (bool $yes): bool => !$yes));
        $importsReady = collect($companyData)->every(static fn (array $row): bool => $row['master_import_ready']);
        if (!$schemaReady) {
            $status = 'SCHEMA_MIGRATION_OR_INDEX_REVIEW_REQUIRED';
        } elseif (!$importsReady) {
            $status = 'SCHEMA_READY_COMPANY_IMPORTS_PENDING';
        } else {
            $status = 'SCHEMA_READY_WRITER_NOT_SWITCHED';
        }

        $result = [
            'contract' => 'ERP-COA-UNIFIED-PT-I03',
            'mode' => 'READ_ONLY_NO_HTTP_SCOPE',
            'status' => $status,
            'schema_ready' => $schemaReady,
            'missing_tables' => $missing,
            'companies' => $companyData,
            'posting_writer' => 'LEGACY_UNCHANGED',
            'company_writer_armed' => false,
            'data_backfilled' => false,
            'legacy_journals_deleted' => 0,
            'ledger_writes' => 0,
            'database_writes' => 0,
            'runtime_http_verified' => false,
            'next_step' => !$importsReady
                ? 'Import and verify MDMF/APB CoA only after Finance review. Do not post to new journal tables.'
                : 'Validate journal invariants and finance signoff before a separate writer cutover.',
        ];

        if ($this->option('json')) $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        else {
            $this->line('PT Journal: '.$status);
            foreach ($companyData as $pt => $row) $this->line("{$pt}: {$row['master_accounts']} akun / {$row['postable_accounts']} dapat digunakan");
        }
        return self::SUCCESS;
    }
}
