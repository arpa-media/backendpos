<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF03Hf05StagingIntegrationService;
use App\Services\Finance\FinanceF03Hf07PtLedgerShadowService;
use App\Services\Finance\PtSingleWriterCutoverLockedGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Throwable;

/** No POST/REVERSAL/cutover entrypoint. Works without November fixtures. */
final class FinanceF03Hf07ShadowLedgerAuditCommand extends Command
{
    protected $signature = 'finance:f03-hf07-audit
        {--company=BKJB : BKJB, MDMF or APB}
        {--period=ALL : ALL or YYYY-MM; includes earlier PT opening movements}
        {--json : Print structured report}';

    protected $description = 'Read-only PT GL shadow trial balance and GP/reader/callback cutover blockers (never activates production).';

    public function handle(FinanceF03Hf07PtLedgerShadowService $shadow): int
    {
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            $period = strtoupper(trim((string) $this->option('period')));
            $ledger = $shadow->inspect($company, $period);
            $locked = false;
            try {
                (new PtSingleWriterCutoverLockedGate())->assertCanSwitchWriter();
            } catch (LogicException $e) {
                $locked = str_contains($e->getMessage(), 'single-writer production cutover is not authorized');
            }
            $callback = app(FinanceF03Hf05StagingIntegrationService::class)
                ->lockedCallbackProof($company, '00000000000000000000000000');
            $readers = self::activeReaders();
            $periodEvidence = null;
            if ($period !== 'ALL') {
                $row = Schema::hasTable('finance_v1_i06_period_controls')
                    ? DB::table('finance_v1_i06_period_controls')
                        ->where('company_code', $company)->where('period_ym', $period)
                        ->first(['is_locked', 'approval_reference']) : null;
                $periodEvidence = [
                    'period' => $period, 'record_present' => $row !== null,
                    'locked' => $row ? (bool) $row->is_locked : null,
                    'approval_present' => $row && mb_strlen(trim((string) $row->approval_reference)) >= 10,
                ];
            }
            $blockers = [
                'I11_I18_PRODUCTION_DOMAIN_CALLBACKS_NOT_SWITCHED',
                'ACTIVE_GP_GL_REPORT_READERS_NOT_SWITCHED',
                'HTTP_SPATIE_PERIOD_NEGATIVE_TESTS_NOT_CERTIFIED',
                'HISTORICAL_OPENING_AND_TRIAL_BALANCE_SIGNOFF_PENDING',
                'CONTROLLER_DBA_CUTOVER_APPROVAL_PENDING',
            ];
            if (!$locked || !($callback['afterPtPost_locked'] ?? false)
                || !($callback['afterPtReversal_locked'] ?? false)) {
                $blockers[] = 'CRITICAL_PT_CUTOVER_GATE_UNEXPECTEDLY_OPEN';
            }
            if (($ledger['posted_journal_count'] ?? 0) === 0) $blockers[] = 'POSTED_PT_FIXTURE_NOT_AVAILABLE';
            if (($ledger['journal_findings'] ?? []) !== [] || !($ledger['balance_certified'] ?? false)) {
                $blockers[] = 'PT_SHADOW_LEDGER_PARITY_NOT_CERTIFIED';
            }
            if ($periodEvidence !== null && (!$periodEvidence['record_present']
                || $periodEvidence['locked'] || !$periodEvidence['approval_present'])) {
                $blockers[] = 'ACCOUNTING_PERIOD_NOT_EXPLICIT_OPEN_WITH_APPROVAL';
            }
            $result = [
                'contract' => 'ERP-FIX-FINANCE-F03-HF07',
                'mode' => 'CLI_READ_ONLY_NO_FIXTURE_REQUIRED',
                'status' => $ledger['status'] === 'NO_POSTED_PT_FIXTURES'
                    ? 'NO_POSTED_PT_FIXTURE_CUTOVER_LOCKED'
                    : (($ledger['journal_findings'] ?? []) !== []
                        ? 'PT_SHADOW_REVIEW_REQUIRED_CUTOVER_LOCKED'
                        : 'PT_SHADOW_MATH_ONLY_CUTOVER_LOCKED'),
                'company_code' => $company, 'period' => $period,
                'ledger' => array_replace($ledger, [
                    'row_count' => count($ledger['rows'] ?? []),
                    'rows_sample' => array_slice($ledger['rows'] ?? [], 0, 20),
                    'rows' => null,
                ]),
                'source_reader_inventory' => $readers,
                'callback_negative_gate_test' => $callback,
                'single_writer_gate_locked' => $locked,
                'period_evidence' => $periodEvidence,
                'blocking_codes' => array_values(array_unique($blockers)),
                'active_gp_writer' => 'LEGACY_UNCHANGED',
                'active_gl_consumer' => 'LEGACY_UNCHANGED',
                'production_callback_dispatch_enabled' => false,
                'cutover_approved' => false,
                'http_spatie_negative_verified' => false,
                'database_writes' => 0, 'gl_posted' => false,
                'next' => 'Continue F04 GP draft UI safely. Cutover remains blocked until actual PT POST/REVERSAL fixtures and signed accounting/access parity.',
            ];
            if (!$locked) $result['status'] = 'CRITICAL_GATE_REVIEW_REQUIRED_NO_WRITES';
            $exit = !$locked ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $result = [
                'contract' => 'ERP-FIX-FINANCE-F03-HF07', 'mode' => 'READ_ONLY_SAFE_STOP',
                'status' => 'AUDIT_SAFE_STOP', 'findings' => [substr($e->getMessage(), 0, 300)],
                'database_writes' => 0, 'gl_posted' => false, 'cutover_approved' => false,
            ];
            $exit = self::FAILURE;
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return $exit;
    }

    private static function activeReaders(): array
    {
        $paths = [
            'I12_SETTLEMENT' => 'Services/ErpV11/I12SettlementService.php',
            'I17_HPP' => 'Services/ErpV11/I17HppCategoryPostingService.php',
            'GENERAL_POSTING' => 'Services/Finance/FinanceGeneralPostingService.php',
            'GENERAL_LEDGER' => 'Services/Finance/FinanceGeneralLedgerService.php',
            'FINANCIAL_STATEMENTS' => 'Services/Finance/FinanceFinancialStatementService.php',
        ];
        $items = [];
        foreach ($paths as $module => $rel) {
            $path = app_path($rel);
            $text = is_file($path) ? (string) file_get_contents($path) : '';
            $items[] = [
                'module' => $module, 'source_file_exists' => $text !== '',
                'legacy_journal_header_reference' => str_contains($text, 'finance_journal_entries'),
                'legacy_journal_line_reference' => str_contains($text, 'finance_journal_entry_lines'),
                'pt_journal_header_reference' => str_contains($text, 'finance_pt_journal_entries'),
                'pt_journal_line_reference' => str_contains($text, 'finance_pt_journal_lines'),
                'source_sha256' => $text === '' ? null : hash('sha256', $text),
                'production_pt_reader_certified' => false,
            ];
        }
        return $items;
    }
}
