<?php

namespace App\Services\Finance;

/**
 * Source-level callback inventory only, not an approval that callbacks can
 * already accept PT journal IDs. No source code is rewritten here.
 */
final class PtSingleWriterCallbackParityAudit
{
    private const MODULES = [
        'I11SalesReconciliationService',
        'I12SettlementService',
        'I13PayrollAccrualService',
        'I14FundExpensePostingService',
        'I15StockRequestIntercompanyService',
        'I16OutletShoppingPostingService',
        'I17HppCategoryPostingService',
        'I18PettyCashPostingService',
    ];

    public function inspect(): array
    {
        $filename = base_path('app/Services/Finance/FinanceGeneralPostingService.php');
        $source = is_file($filename) ? file_get_contents($filename) : false;
        $pairs = [];
        foreach (self::MODULES as $module) {
            $before = $source !== false && str_contains($source, $module.'::class)->beforeGeneralPost(');
            $after = $source !== false && str_contains($source, $module.'::class)->afterGeneralPost(');
            $pairs[] = [
                'module' => $module,
                'before_hook_present' => $before,
                'after_hook_present' => $after,
                'pt_journal_id_supported_verified' => false,
            ];
        }
        return [
            'source_present' => $source !== false,
            'legacy_before_after_hooks_complete' => $source !== false
                && count(array_filter($pairs, static fn (array $p): bool => $p['before_hook_present'] && $p['after_hook_present'])) === count(self::MODULES),
            'hook_contracts' => $pairs,
            'pt_callback_compatibility' => 'NOT_YET_VERIFIED',
            'database_writes' => 0,
        ];
    }
}
