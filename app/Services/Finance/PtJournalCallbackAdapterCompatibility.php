<?php

namespace App\Services\Finance;

use LogicException;

/**
 * Source-level inventory of all existing I11-I18 GP callback consumers.
 * No legacy callback is executed: each still expects a legacy journal ID.
 */
final class PtJournalCallbackAdapterCompatibility
{
    private const MODULES = [
        'I11SalesReconciliationService' => '8c756e9eb4d2e76fd4a48d912008503b7a0ac3f0789931f913e5479992228320',
        'I12SettlementService' => '95c8ebe78904a0c5575dd39926f7a3f61e8a1baa416b4cfeaf76cc9f5c2575b5',
        'I13PayrollAccrualService' => '0707a7d49eb3a3c4b7c1de315cdb8b6941e37966121d502c8223a1e2f2b7573d',
        'I14FundExpensePostingService' => 'b286ee706946489932d1d35eabc96685d4d4c147a4d9441087687150e044af26',
        'I15StockRequestIntercompanyService' => '6dd07cfadc0ffaa9ca283f18929c586f99a6a7db2c38c1b5ff6affb4d803c4a9',
        'I16OutletShoppingPostingService' => 'ef44b1e9c55adc53bcb89fc95955cedc68c16164bda72c4d64e4c1771d156275',
        'I17HppCategoryPostingService' => 'de022d43632b826689130839868becbbe0402a4099ff86ad0b8b8b63a1dbd749',
        'I18PettyCashPostingService' => 'aa2ca4b47b423cda47f97a1ecc8ba28d2bfd53bc37de6df6b17654c9aa93e890',
    ];

    /** A read-only inventory, not a compatible dispatcher or permission grant. */
    public function inspect(string $backendRoot): array
    {
        $modules = [];
        $blockers = [];
        foreach (self::MODULES as $name => $expectedHash) {
            $path = rtrim($backendRoot, '/\\').'/app/Services/ErpV11/'.$name.'.php';
            $source = is_file($path) ? file_get_contents($path) : false;
            $present = $source !== false;
            $hashMatch = $present && hash_equals($expectedHash, hash('sha256', $source));
            $hooks = [];
            foreach (['beforeGeneralPost', 'afterGeneralPost', 'beforeGeneralReopen', 'afterGeneralReopen'] as $hook) {
                $hooks[$hook] = $present && preg_match('/\bfunction\s+'.preg_quote($hook, '/').'\s*\(/', $source) === 1;
            }
            $bindsJournalId = $present && (str_contains($source, 'posted_journal_id')
                || str_contains($source, "'journal_entry_id'") || str_contains($source, 'source_journal_id'));
            $readsLegacy = $present && (str_contains($source, "finance_journal_entries")
                || str_contains($source, "finance_journal_entry_lines")
                || str_contains($source, "finance_general_posting_journals"));
            $hasPtJournalContract = $present && str_contains($source, 'finance_pt_journal_entries');
            $modules[] = [
                'module' => $name,
                'source_present' => $present,
                'source_hash_matched' => $hashMatch,
                'hooks' => $hooks,
                'writes_or_links_journal_identity' => $bindsJournalId,
                'reads_legacy_journal_tables' => $readsLegacy,
                'explicit_pt_journal_reference' => $hasPtJournalContract,
                'pt_journal_id_compatibility' => 'UNVERIFIED',
            ];
            if (!$hashMatch) $blockers[] = 'CALLBACK_SOURCE_DRIFT_'.$name;
            if (!$hooks['beforeGeneralPost'] || !$hooks['afterGeneralPost'] || !$hooks['afterGeneralReopen']) {
                $blockers[] = 'CALLBACK_HOOK_SIGNATURE_REVIEW_'.$name;
            }
            if ($bindsJournalId && !$hasPtJournalContract) {
                $blockers[] = 'PT_JOURNAL_LINK_ADAPTER_REQUIRED_'.$name;
            }
            if ($readsLegacy) $blockers[] = 'LEGACY_LEDGER_CONSUMER_REVIEW_'.$name;
        }

        // Observed I12 consumes legacy journal entries, and I17 directly reads
        // the legacy line table. These must be replaced before PT-ID callbacks.
        $blockers[] = 'I12_SETTLEMENT_LEGACY_SOURCE_LINK_REWRITE_REQUIRED';
        $blockers[] = 'I17_HPP_LEGACY_GL_LINE_REWRITE_REQUIRED';
        $blockers[] = 'LEGACY_CALLBACK_FK_AND_IDENTITY_PARITY_NOT_ATTESTED';

        return [
            'contract' => 'ERP-COA-UNIFIED-PT-I04-P09',
            'mode' => 'READ_ONLY_SOURCE_CONTRACT',
            'modules' => $modules,
            'blockers' => array_values(array_unique($blockers)),
            'production_callbacks_compatible' => false,
            'legacy_callback_dispatch_executed' => false,
            'database_writes' => 0,
        ];
    }

    /** No bypass or real callback dispatch is exposed by P09. */
    public function assertPtCallbackDispatchAllowed(): never
    {
        throw new LogicException('PT journal callback adapters for I11-I18 require separately approved FK and ID migration.');
    }
}
