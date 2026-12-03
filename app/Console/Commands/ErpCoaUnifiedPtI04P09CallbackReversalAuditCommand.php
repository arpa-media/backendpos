<?php

namespace App\Console\Commands;

use App\Services\Finance\PtJournalCallbackAdapterCompatibility;
use App\Services\Finance\PtJournalPeriodEvidenceService;
use App\Services\Finance\PtJournalReversalBlueprint;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class ErpCoaUnifiedPtI04P09CallbackReversalAuditCommand extends Command
{
    protected $signature = 'erp-coa:pt-callback-reversal-audit
        {--company= : BKJB|MDMF|APB}
        {--posting= : Existing GP ULID, not a fund request ID}
        {--journal= : Optional PT journal ULID for reversal blueprint}
        {--reversal-date= : YYYY-MM-DD, required with journal}
        {--reason= : Explicit audit-preview reason, required with journal}
        {--json : JSON operator report}';
    protected $description = 'Read-only callback, reversal and finance-period CoA per PT compatibility audit';

    public function handle(
        PtJournalCallbackAdapterCompatibility $callbackAudit,
        PtJournalPeriodEvidenceService $periodEvidence,
        PtJournalReversalBlueprint $reversal
    ): int {
        try {
            $pt = strtoupper(trim((string) ($this->option('company') ?? '')));
            $gpId = trim((string) ($this->option('posting') ?? ''));
            if (!in_array($pt, ['BKJB', 'MDMF', 'APB'], true)
                || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $gpId) !== 1) {
                throw new \InvalidArgumentException('PT atau ULID General Posting tidak valid.');
            }
            $gp = DB::table('finance_general_postings')->where('company_code', $pt)
                ->where('id', $gpId)->first(['id', 'company_code', 'status', 'posting_no',
                    'source_code', 'posting_version', 'journal_date', 'business_date']);
            if (!$gp) throw new \InvalidArgumentException('General Posting tidak ditemukan pada perusahaan.');

            $callback = $callbackAudit->inspect(base_path());
            $reversalDate = trim((string) ($this->option('reversal-date') ?? ''));
            $journalId = trim((string) ($this->option('journal') ?? ''));
            $period = $periodEvidence->inspect($pt, (string) $gp->business_date,
                $reversalDate !== '' ? $reversalDate : (string) $gp->journal_date);
            $blueprint = null;
            $blockers = $callback['blockers'];

            if ($journalId !== '') {
                if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $journalId) !== 1
                    || $reversalDate === '' || trim((string) $this->option('reason')) === '') {
                    throw new \InvalidArgumentException('Reversal preview perlu ULID PT journal, tanggal dan alasan eksplisit.');
                }
                if (!Schema::hasTable('finance_pt_general_posting_links')) {
                    $blockers[] = 'P05_PT_GP_LINK_MIGRATION_PENDING';
                } else {
                    $link = DB::table('finance_pt_general_posting_links')
                        ->where('company_code', $pt)->where('general_posting_id', $gpId)
                        ->where('journal_entry_id', $journalId)->first([
                            'company_code', 'general_posting_id', 'posting_version', 'journal_entry_id',
                        ]);
                    $entry = $link ? DB::table('finance_pt_journal_entries')
                        ->where('company_code', $pt)->where('id', $journalId)->first([
                            'id', 'company_code', 'status', 'source_type', 'source_id',
                            'journal_date', 'business_date', 'reversal_journal_id',
                            'reversal_of_journal_id', 'total_debit', 'total_credit',
                        ]) : null;
                    if (!$link || !$entry) {
                        $blockers[] = 'PT_GP_JOURNAL_LINK_NOT_FOUND';
                    } else {
                        $lines = DB::table('finance_pt_journal_lines')
                            ->where('company_code', $pt)->where('journal_entry_id', $journalId)
                            ->orderBy('line_no')->limit(101)
                            ->get(['company_code', 'company_coa_id', 'account_code', 'account_name',
                                'account_type', 'normal_balance', 'debit', 'credit'])
                            ->map(static fn ($line): array => (array) $line)->all();
                        $linkData = (array) $link;
                        $linkData['posting_version'] = (int) $linkData['posting_version'];
                        try {
                            $blueprint = $reversal->prepare((array) $entry, $linkData, $lines,
                                $reversalDate, (string) $this->option('reason'));
                        } catch (\InvalidArgumentException $error) {
                            $blockers[] = 'REVERSAL_BLUEPRINT_REVIEW_REQUIRED';
                        }
                    }
                }
            }

            $blockers[] = 'REAL_PT_CALLBACK_AND_FK_ADAPTERS_NOT_APPROVED';
            $blockers[] = 'GP_REVERSAL_STILL_WRITES_LEGACY_JOURNAL';
            $blockers[] = 'FINANCE_PERIOD_CONTROL_NOT_WIRED_TO_ACTIVE_GP_WRITER';
            $blockers[] = 'PT_SCOPE_SANCTUM_MATRIX_HTTP_401_403_NOT_ATTESTED';
            $blockers[] = 'FINANCE_DBA_CUTOVER_SIGNOFF_PENDING';
            $result = [
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P09',
                'mode' => 'CLI_READ_ONLY_EXACT_PT_GP_NO_HTTP',
                'status' => 'CALLBACK_REVERSAL_CONTRACT_REVIEW_REQUIRED',
                'company_code' => $pt,
                'general_posting_id' => (string) $gp->id,
                'posting_no' => (string) $gp->posting_no,
                'source_code' => (string) $gp->source_code,
                'posting_status' => (string) $gp->status,
                'callback_compatibility' => $callback,
                'period_evidence' => $period,
                'reversal_preview' => $blueprint,
                'blocking_codes' => array_values(array_unique($blockers)),
                'writer' => 'LEGACY_UNCHANGED',
                'real_callbacks_invoked' => false,
                'runtime_http_verified' => false,
                'database_writes' => 0,
                'gp_drafts_created' => 0,
                'gl_writes' => 0,
            ];
            $this->writeAuditResult($result);
            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->writeAuditResult([
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P09',
                'status' => 'SAFE_STOP',
                'reason' => $error->getMessage(),
                'database_writes' => 0,
                'gl_writes' => 0,
            ]);
            return self::FAILURE;
        }
    }

    private function writeAuditResult(array $result): void
    {
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info((string) $result['status']);
            if (isset($result['reason'])) $this->error((string) $result['reason']);
            foreach ($result['blocking_codes'] ?? [] as $code) $this->warn('- '.$code);
        }
    }
}
