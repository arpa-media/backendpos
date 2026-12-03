<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Inventory the I11-I18 callback contract and actual MySQL FK topology.
 * Does not invoke handlers, repair foreign keys or change the active ledger.
 */
final class FinanceF03Hf02CallbackFkCompatibilityService
{
    private const CALLBACKS = [
        'I11' => ['file' => 'I11SalesReconciliationService.php', 'sha256' => '8c756e9eb4d2e76fd4a48d912008503b7a0ac3f0789931f913e5479992228320', 'risk' => 'RECON_LINK_AND_SETTLEMENT_SOURCE'],
        'I12' => ['file' => 'I12SettlementService.php', 'sha256' => '95c8ebe78904a0c5575dd39926f7a3f61e8a1baa416b4cfeaf76cc9f5c2575b5', 'risk' => 'LEGACY_RECON_JOURNAL_LOOKUP'],
        'I13' => ['file' => 'I13PayrollAccrualService.php', 'sha256' => '39cafcad87302e734e8e9257a1b51459bb6c83d2025d9a7c1ecc32d235510283', 'risk' => 'PAYROLL_POST_AND_REVERSAL_REFERENCE'],
        'I14' => ['file' => 'I14FundExpensePostingService.php', 'sha256' => 'b286ee706946489932d1d35eabc96685d4d4c147a4d9441087687150e044af26', 'risk' => 'FUND_EXPENSE_EVENT_REFERENCE'],
        'I15' => ['file' => 'I15StockRequestIntercompanyService.php', 'sha256' => '6dd07cfadc0ffaa9ca283f18929c586f99a6a7db2c38c1b5ff6affb4d803c4a9', 'risk' => 'STOCK_INTERCOMPANY_REFERENCE'],
        'I16' => ['file' => 'I16OutletShoppingPostingService.php', 'sha256' => 'ef44b1e9c55adc53bcb89fc95955cedc68c16164bda72c4d64e4c1771d156275', 'risk' => 'OUTLET_SHOPPING_EVENT_REFERENCE'],
        'I17' => ['file' => 'I17HppCategoryPostingService.php', 'sha256' => '38edc03f80414ba4d2785152a21e4badfbf2b65a46a6ec59480d4577a34f9362', 'risk' => 'DIRECT_LEGACY_JOURNAL_LINE_READER'],
        'I18' => ['file' => 'I18PettyCashPostingService.php', 'sha256' => 'aa2ca4b47b423cda47f97a1ecc8ba28d2bfd53bc37de6df6b17654c9aa93e890', 'risk' => 'PETTY_CASH_EVENT_REFERENCE'],
    ];

    public function inspect(string $companyCode, ?string $postingId = null): array
    {
        $companyCode = strtoupper(trim($companyCode));
        if (!in_array($companyCode, ['BKJB', 'MDMF', 'APB'], true)) {
            throw new RuntimeException('Company hanya BKJB, MDMF, atau APB. Audit per PT diperlukan.');
        }
        $sourceIssues = [];
        $callbackRows = [];
        foreach (self::CALLBACKS as $name => $rule) {
            $source = base_path('app/Services/ErpV11/'.$rule['file']);
            $present = is_file($source);
            $hash = $present ? hash_file('sha256', $source) : null;
            $content = $present ? (string) file_get_contents($source) : '';
            $hasPost = (bool) preg_match('/function\s+afterGeneralPost\s*\(/', $content);
            $hasReopen = (bool) preg_match('/function\s+afterGeneralReopen\s*\(/', $content);
            $sourceMatched = $hash === $rule['sha256'];
            if (!$sourceMatched || !$hasPost || !$hasReopen) $sourceIssues[] = 'CALLBACK_SOURCE_SIGNATURE_DRIFT_'.$name;
            $callbackRows[] = [
                'module' => $name,
                'service' => $rule['file'],
                'risk' => $rule['risk'],
                'baseline_sha256_matched' => $sourceMatched,
                'after_general_post_present' => $hasPost,
                'after_general_reopen_present' => $hasReopen,
                'reads_legacy_journal_entries' => str_contains($content, 'finance_journal_entries'),
                'reads_legacy_journal_lines' => str_contains($content, 'finance_journal_entry_lines'),
                'pt_callback_dispatch_ready' => false,
                'handler_invoked' => false,
            ];
        }

        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Inventaris FK F03-HF02 memerlukan MySQL/MariaDB read-only.');
        }
        $rows = DB::select(<<<'SQL'
SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name,
       REFERENCED_TABLE_NAME AS referenced_table, REFERENCED_COLUMN_NAME AS referenced_column,
       CONSTRAINT_NAME AS constraint_name
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE()
  AND REFERENCED_TABLE_NAME IN (
    'finance_journal_entries', 'finance_journal_entry_lines',
    'finance_pt_journal_entries', 'finance_pt_journal_lines'
  )
ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION
LIMIT 201
SQL);
        $issues = $sourceIssues;
        if (count($rows) > 200) $issues[] = 'FK_INVENTORY_TRUNCATED';
        $foreignKeys = [];
        $consumerTables = [];
        foreach (array_slice($rows, 0, 200) as $fk) {
            $legacy = $fk->referenced_table === 'finance_journal_entries'
                || $fk->referenced_table === 'finance_journal_entry_lines';
            if ($legacy) $consumerTables[$fk->table_name] = true;
            $classification = !$legacy ? 'PT_JOURNAL_FK' : (
                in_array($fk->table_name, ['finance_journal_entry_lines', 'finance_general_posting_journals'], true)
                    ? 'PRESERVE_LEGACY_HISTORY_FK' : 'DOMAIN_ADAPTER_REQUIRED_BEFORE_PT_ID'
            );
            $foreignKeys[] = [
                'table' => $fk->table_name,
                'column' => $fk->column_name,
                'references_table' => $fk->referenced_table,
                'references_column' => $fk->referenced_column,
                'constraint' => $fk->constraint_name,
                'classification' => $classification,
            ];
        }

        $reference = null;
        if ($postingId !== null && trim($postingId) !== '') {
            $reference = app(FinanceF03Hf02JournalReferenceAdapter::class)
                ->inspect($companyCode, trim($postingId));
            foreach ($reference['issues'] as $issue) $issues[] = 'SAMPLE_GP_'.$issue;
        }
        // In this patch NONE of the legacy FK callbacks has been re-routed.
        // An audit pass is an inventory pass, never approval to POST.
        $blocking = [
            'I11_I18_PT_CALLBACK_DISPATCH_NOT_MIGRATED',
            'LEGACY_FK_CONSUMERS_MUST_KEEP_LEGACY_REFERENCES',
            'GP_PT_WRITER_SWITCH_LOCKED',
            'GP_GL_PT_CONSUMER_SWITCH_LOCKED',
            'PERIOD_HTTP_SPATIE_LIVE_CERTIFICATION_PENDING',
            'HISTORICAL_OPENING_BALANCE_AND_TRIAL_BALANCE_SIGNOFF_PENDING',
            'FINANCE_CONTROLLER_DBA_SIGNOFF_PENDING',
        ];
        if ($issues !== []) $blocking[] = 'F03_HF02_AUDIT_FINDINGS_REVIEW_REQUIRED';
        return [
            'contract' => 'ERP-FIX-FINANCE-F03-HF02',
            'mode' => 'CLI_READ_ONLY_CALLBACK_FK_INVENTORY',
            'status' => $issues === []
                ? 'CALLBACK_FK_INVENTORY_PASS_CUTOVER_LOCKED'
                : 'CALLBACK_FK_INVENTORY_REVIEW_REQUIRED_CUTOVER_LOCKED',
            'company_code' => $companyCode,
            'callback_coverage' => $callbackRows,
            'foreign_key_inventory' => $foreignKeys,
            'fk_inventory_complete' => count($rows) <= 200,
            'legacy_fk_consumer_tables' => array_keys($consumerTables),
            'sample_general_posting' => $reference,
            'findings' => array_values(array_unique($issues)),
            'blocking_codes' => $blocking,
            'pt_journal_id_usable_as_legacy_journal_fk' => false,
            'production_callback_dispatch_enabled' => false,
            'writer_armed' => false,
            'gl_consumer_switched' => false,
            'database_writes' => 0,
            'gl_posted' => false,
            'next' => 'Review I11-I18 domain callback migrations, FK routing, live parity, period/access tests, and controller/DBA signoffs before any separate explicit cutover.',
        ];
    }
}
