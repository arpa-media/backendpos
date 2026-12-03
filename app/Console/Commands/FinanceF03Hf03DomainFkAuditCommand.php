<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF03Hf03PtDomainJournalAdapter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Runtime read-only schema/consumer proof. No posting or data repair. */
final class FinanceF03Hf03DomainFkAuditCommand extends Command
{
    protected $signature = 'finance:f03-hf03-audit
        {--company=BKJB : BKJB / MDMF / APB}
        {--posting= : Optional existing General Posting ULID sample}
        {--json : JSON output}';

    protected $description = 'READ-ONLY: PT domain FK migration, callback source link and GP journal identity (POST LOCKED).';

    public function handle(FinanceF03Hf03PtDomainJournalAdapter $adapter): int
    {
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            if (!in_array($company, ['BKJB','MDMF','APB'], true)) {
                throw new \InvalidArgumentException('Company harus BKJB, MDMF, atau APB.');
            }
            if (!in_array(DB::getDriverName(), ['mysql','mariadb'], true)) {
                throw new \LogicException('FK audit memerlukan MySQL/MariaDB.');
            }
            $table = FinanceF03Hf03PtDomainJournalAdapter::TABLE;
            if (!Schema::hasTable($table)) {
                throw new \LogicException('Migration F03-HF03 belum dijalankan.');
            }
            $foreign = DB::select(<<<'SQL'
SELECT CONSTRAINT_NAME AS constraint_name, COLUMN_NAME AS column_name,
       REFERENCED_TABLE_NAME AS target_table, REFERENCED_COLUMN_NAME AS target_column
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'finance_f03_hf03_pt_domain_journal_refs'
  AND REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION
SQL);
            $expected = [
                'f03hf03_gp_fk' => ['general_posting_id:finance_general_postings:id'],
                'f03hf03_pt_domain_ref_fk' => [
                    'company_code:finance_pt_journal_entries:company_code',
                    'journal_entry_id:finance_pt_journal_entries:id',
                ],
                'f03hf03_pt_reverse_ref_fk' => [
                    'company_code:finance_pt_journal_entries:company_code',
                    'reversal_journal_id:finance_pt_journal_entries:id',
                ],
            ];
            $actual = [];
            foreach ($foreign as $fk) {
                $actual[$fk->constraint_name][] = $fk->column_name.':'.$fk->target_table.':'.$fk->target_column;
            }
            $findings = [];
            foreach ($expected as $name => $columns) {
                if (($actual[$name] ?? []) !== $columns) $findings[] = 'PT_DOMAIN_FK_MISSING_OR_DRIFT_'.$name;
            }
            if (count($foreign) !== 5) $findings[] = 'PT_DOMAIN_FK_INVENTORY_NOT_EXACTLY_FIVE_COLUMNS';
            $unique = Schema::hasIndex($table, 'f03hf03_gp_version_module_uq');
            if (!$unique) $findings[] = 'PT_DOMAIN_GP_VERSION_MODULE_UNIQUE_INDEX_MISSING';
            $legacy = DB::select(<<<'SQL'
SELECT TABLE_NAME AS table_name, CONSTRAINT_NAME AS constraint_name, COLUMN_NAME AS column_name
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE()
  AND REFERENCED_TABLE_NAME = 'finance_journal_entries'
ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION
SQL);
            $protected = [
                'fin_gen_j_entry_fk' => 'finance_general_posting_journals',
                'fin_gen_j_rev_fk' => 'finance_general_posting_journals',
                'finance_journal_entry_lines_journal_entry_id_foreign' => 'finance_journal_entry_lines',
            ];
            foreach ($protected as $constraint => $sourceTable) {
                if (!array_filter($legacy, static fn ($fk) =>
                    $fk->constraint_name === $constraint && $fk->table_name === $sourceTable)) {
                    $findings[] = 'PROTECTED_LEGACY_FK_MISSING_'.$constraint;
                }
            }
            $recordCount = DB::table($table)->where('company_code', $company)->count();
            if ($recordCount !== 0) $findings[] = 'PT_DOMAIN_ROWS_EXIST_WHILE_SINGLE_WRITER_GATE_LOCKED';
            $sample = $this->option('posting')
                ? $adapter->inspect($company, trim((string) $this->option('posting'))) : null;
            foreach ($sample['findings'] ?? [] as $finding) $findings[] = 'SAMPLE_GP_'.$finding;
            $result = [
                'contract' => 'ERP-FIX-FINANCE-F03-HF03',
                'mode' => 'CLI_READ_ONLY_PT_DOMAIN_FK_AUDIT',
                'status' => $findings === [] ? 'PT_DOMAIN_FK_SCHEMA_PASS_DISPATCH_LOCKED' : 'PT_DOMAIN_FK_REVIEW_REQUIRED_DISPATCH_LOCKED',
                'company_code' => $company,
                'pt_domain_link_table_present' => true,
                'foreign_key_inventory' => array_map(static fn ($fk) => (array) $fk, $foreign),
                'pt_domain_fk_composite_checks_pass' => $findings === [],
                'legacy_fk_reference_count' => count($legacy),
                'legacy_fk_preserved' => !array_filter($findings, static fn ($issue) => str_starts_with($issue, 'PROTECTED_LEGACY_FK_MISSING')),
                'pt_domain_ref_count' => $recordCount,
                'sample_general_posting' => $sample,
                'findings' => array_values(array_unique($findings)),
                'callback_i11_i18_production_switched' => false,
                'active_gp_writer' => 'LEGACY_UNCHANGED',
                'active_gl_consumer' => 'LEGACY_UNCHANGED',
                'single_writer_gate' => 'LOCKED',
                'database_writes' => 0,
                'gl_posted' => false,
                'next' => 'Review FK inventory and domain/source parity; later migrate I12/I17 active readers and certify callback transaction before cutover.',
            ];
            $exit = $findings === [] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $error) {
            $result = [
                'contract' => 'ERP-FIX-FINANCE-F03-HF03',
                'mode' => 'CLI_READ_ONLY_PT_DOMAIN_FK_AUDIT',
                'status' => 'SAFE_STOP_READ_ONLY_AUDIT_FAILED',
                'findings' => [substr($error->getMessage(), 0, 250)],
                'single_writer_gate' => 'LOCKED',
                'database_writes' => 0,
                'gl_posted' => false,
            ];
            $exit = self::FAILURE;
        }
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line('F03-HF03 '.$result['status']);
            foreach ($result['findings'] as $issue) $this->warn((string) $issue);
            $this->warn('GP/GL V11 cutover tetap LOCKED; audit ini tidak melakukan POST.');
        }
        return $exit;
    }
}
