<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * A PT-specific callback implementation using the HF03 domain reference table.
 * Not wired to the active GP writer. Both mutation entrypoints reject through
 * PtSingleWriterCutoverLockedGate BEFORE any SQL write or callback execution.
 */
final class FinanceF03Hf04PtCallbackBridge
{
    // Independent fail-closed gate: lifting the older writer gate alone is insufficient.
    private const DOMAIN_LIFECYCLE_CERTIFIED = false;

    /** Explain which domain callback would be needed for a GP, without mutations. */
    public function preview(string $company, string $gpId): array
    {
        $state = app(FinanceF03Hf03PtDomainJournalAdapter::class)->inspect($company, $gpId);
        $sources = $state['domain_sources'];
        $findings = $state['findings'];
        if (count($sources) > 1) $findings[] = 'MULTIPLE_DOMAIN_CALLBACK_SOURCES';
        foreach ($sources as $source) {
            if (!$source['company_verified']) $findings[] = 'DOMAIN_SOURCE_WRONG_COMPANY';
            if ($source['legacy_posted_journal_id'] || $source['legacy_reversal_journal_id']) {
                $findings[] = 'SOURCE_ALREADY_LINKED_TO_LEGACY_JOURNAL';
            }
            if (!in_array($source['status'], ['DRAFT','LINK_ONLY'], true)
                && $state['gp_status'] === 'DRAFT') {
                $findings[] = 'DRAFT_GP_DOMAIN_STATUS_NOT_DRAFT';
            }
        }
        return [
            'contract' => 'ERP-FIX-FINANCE-F03-HF04',
            'mode' => 'READ_ONLY_PT_CALLBACK_PLAN',
            'company_code' => $state['company_code'],
            'general_posting_id' => $gpId,
            'gp_status' => $state['gp_status'],
            'source_module' => count($sources) === 1 ? $sources[0]['module'] : null,
            'source_table' => count($sources) === 1 ? $sources[0]['source_table'] : null,
            'source_row_id' => count($sources) === 1 ? $sources[0]['source_row_id'] : null,
            'requires_pt_domain_callback' => count($sources) === 1,
            'findings' => array_values(array_unique($findings)),
            'production_dispatch_enabled' => false,
            'database_writes' => 0,
            'gl_posted' => false,
        ];
    }

    /** Future GP transaction entrypoint, intentionally unarmable in HF04. */
    public function afterPtPost(string $company, string $gpId, string $ptJournalId): array
    {
        (new PtSingleWriterCutoverLockedGate())->assertCanSwitchWriter();
        if (!self::DOMAIN_LIFECYCLE_CERTIFIED) {
            throw new LogicException('PT domain lifecycle and all eight source-module consumers are not certified.');
        }
        return $this->recordPostWithinExistingTransaction($company, $gpId, $ptJournalId);
    }

    /** Future reversal transaction entrypoint, intentionally unarmable in HF04. */
    public function afterPtReversal(string $company, string $gpId, string $reversalJournalId): array
    {
        (new PtSingleWriterCutoverLockedGate())->assertCanSwitchWriter();
        if (!self::DOMAIN_LIFECYCLE_CERTIFIED) {
            throw new LogicException('PT domain reversal lifecycle and downstream dependencies are not certified.');
        }
        return $this->recordReversalWithinExistingTransaction($company, $gpId, $reversalJournalId);
    }

    private function recordPostWithinExistingTransaction(string $company, string $gpId, string $ptJournalId): array
    {
        self::transactionRequired();
        $gp = DB::table('finance_general_postings')->where('company_code', $company)
            ->where('id', $gpId)->lockForUpdate()->first();
        if (!$gp || $gp->status !== 'POSTED' || (int) $gp->posting_version < 1) {
            throw new LogicException('PT callback requires already-posted GP in the SAME transaction.');
        }
        $identity = app(FinanceF03Hf02JournalReferenceAdapter::class)->inspect($company, $gpId);
        $active = $identity['current_version_reference'];
        if ($identity['issues'] !== [] || !$active || $active['ledger_system'] !== FinanceF03Hf02JournalReferenceAdapter::PT
            || !$active['safe_for_pt_fk'] || $active['journal_entry_id'] !== $ptJournalId
            || $active['journal_status'] !== 'POSTED') {
            throw new LogicException('PT GP/version/journal identity invalid.');
        }
        $domain = app(FinanceF03Hf03PtDomainJournalAdapter::class)->inspect($company, $gpId);
        if (array_diff($domain['findings'], ['PT_POSTED_GP_WITHOUT_ACTIVE_DOMAIN_LINK']) !== []) {
            throw new LogicException('PT domain callback is not clean.');
        }
        $sources = $domain['domain_sources'];
        if ($sources === []) return ['status' => 'NO_DOMAIN_CALLBACK', 'idempotent' => true];
        if (count($sources) !== 1 || !$sources[0]['company_verified']
            || $sources[0]['legacy_posted_journal_id'] || $sources[0]['legacy_reversal_journal_id']) {
            throw new LogicException('One source per GP; no legacy journal identity permitted.');
        }
        $source = $sources[0];
        if (!in_array($source['status'], ['DRAFT','LINK_ONLY'], true)) {
            throw new LogicException('PT domain source must still be unposted in legacy namespace.');
        }
        $existing = DB::table(FinanceF03Hf03PtDomainJournalAdapter::TABLE)
            ->where('company_code', $company)->where('general_posting_id', $gpId)
            ->where('posting_version', $gp->posting_version)->where('module', $source['module'])
            ->lockForUpdate()->first();
        if ($existing) {
            if ((string) $existing->journal_entry_id === $ptJournalId
                && (string) $existing->source_table === $source['source_table']
                && (string) $existing->source_row_id === $source['source_row_id']
                && $existing->status === 'POSTED') {
                return ['status' => 'POSTED_REFERENCE_EXISTS', 'idempotent' => true];
            }
            throw new LogicException('PT callback collision for GP/version/module.');
        }
        $journal = DB::table('finance_pt_journal_entries')->where('company_code', $company)
            ->where('id', $ptJournalId)->lockForUpdate()
            ->first(['id','journal_no','status','snapshot_sha256','reversal_journal_id']);
        if (!$journal || $journal->status !== 'POSTED' || $journal->reversal_journal_id) {
            throw new LogicException('PT journal is not an active original POSTED entry.');
        }
        DB::table(FinanceF03Hf03PtDomainJournalAdapter::TABLE)->insert([
            'id' => (string) Str::ulid(),
            'company_code' => $company,
            'general_posting_id' => $gpId,
            'posting_version' => $gp->posting_version,
            'module' => $source['module'],
            'source_table' => $source['source_table'],
            'source_row_id' => $source['source_row_id'],
            'journal_entry_id' => $ptJournalId,
            'journal_no' => (string) $journal->journal_no,
            'reversal_journal_id' => null,
            'status' => 'POSTED',
            'source_fingerprint' => (string) $gp->source_fingerprint,
            'source_snapshot_sha256' => (string) $journal->snapshot_sha256,
            'posted_at' => now(), 'reversed_at' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return ['status' => 'PT_DOMAIN_REFERENCE_INSERTED', 'idempotent' => false];
    }

    private function recordReversalWithinExistingTransaction(string $company, string $gpId, string $reversalJournalId): array
    {
        self::transactionRequired();
        $gp = DB::table('finance_general_postings')->where('company_code', $company)
            ->where('id', $gpId)->lockForUpdate()->first();
        if (!$gp || (int) $gp->posting_version < 1) throw new InvalidArgumentException('PT GP invalid for reversal.');
        $link = DB::table(FinanceF03Hf03PtDomainJournalAdapter::TABLE)
            ->where('company_code', $company)->where('general_posting_id', $gpId)
            ->where('posting_version', $gp->posting_version)->lockForUpdate()->first();
        if (!$link) {
            $domain = app(FinanceF03Hf03PtDomainJournalAdapter::class)->inspect($company, $gpId);
            if ($domain['domain_sources'] !== []) {
                throw new LogicException('Domain has a source but its PT post callback link is missing.');
            }
            return ['status' => 'NO_DOMAIN_CALLBACK', 'idempotent' => true];
        }
        if ($link->status === 'REVERSED') {
            if ($link->reversal_journal_id === $reversalJournalId) {
                return ['status' => 'PT_DOMAIN_REVERSAL_EXISTS', 'idempotent' => true];
            }
            throw new LogicException('PT domain already reversed with a different journal.');
        }
        if ($link->status !== 'POSTED') throw new LogicException('Only PT domain POSTED link can be reversed.');
        $reversal = DB::table('finance_pt_journal_entries')->where('company_code', $company)
            ->where('id', $reversalJournalId)->lockForUpdate()
            ->first(['status','reversal_of_journal_id']);
        if (!$reversal || $reversal->status !== 'POSTED'
            || $reversal->reversal_of_journal_id !== $link->journal_entry_id) {
            throw new LogicException('Reversal journal must reference the exact original PT journal.');
        }
        DB::table(FinanceF03Hf03PtDomainJournalAdapter::TABLE)->where('id', $link->id)
            ->where('status', 'POSTED')->update([
                'status' => 'REVERSED', 'reversal_journal_id' => $reversalJournalId,
                'reversed_at' => now(), 'updated_at' => now(),
            ]);
        return ['status' => 'PT_DOMAIN_REVERSAL_LINKED', 'idempotent' => false];
    }

    private static function transactionRequired(): void
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('PT domain callbacks must run inside the GP atomic transaction.');
        }
    }
}
