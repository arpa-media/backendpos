<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Non-writing cutover write-set proposal. NO production single-writer entrypoint.
 * A future cutover must repeat all checks inside ONE database transaction,
 * including version lock, period/role checks, source callbacks and GP status.
 */
final class PtGpAtomicWriteSetPlanner
{
    public function __construct(
        private readonly PtSingleWriterCutoverReadinessService $readiness,
        private readonly PtGpGlStagingParityService $parity
    ) {
    }

    public function preview(string $company, string $postingId): array
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
            throw new InvalidArgumentException('Perusahaan tidak valid.');
        }
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $postingId)) {
            throw new InvalidArgumentException('Gunakan ID General Posting ULID.');
        }
        $readiness = $this->readiness->evaluate($company);
        if (!empty($readiness['missing_tables']) || !($readiness['companies'][$company]['master_ready'] ?? false)) {
            throw new InvalidArgumentException('Skema jurnal atau CoA PT belum siap.');
        }
        $linkSchemaReady = Schema::hasTable('finance_pt_general_posting_links')
            && Schema::hasIndex('finance_pt_general_posting_links', 'ptgpl_i05_gp_version_uq')
            && Schema::hasIndex('finance_pt_general_posting_links', 'ptgpl_i05_pt_journal_uq');
        $posting = DB::table('finance_general_postings')
            ->where('id', $postingId)->where('company_code', $company)->first([
                'id', 'company_code', 'posting_no', 'posting_version', 'status',
                'source_key', 'source_fingerprint', 'journal_date', 'business_date',
                'outlet_id', 'marking', 'reference_no', 'description',
            ]);
        if (!$posting) throw new InvalidArgumentException('General Posting tidak ditemukan pada PT terpilih.');

        $parity = $this->parity->inspect($company, $postingId);
        $version = (int) $posting->posting_version + 1;
        $sourceKey = 'GENERAL:'.(string) $posting->source_key.':V'.$version;
        $linked = $linkSchemaReady && DB::table('finance_pt_general_posting_links')
            ->where('general_posting_id', $postingId)->where('posting_version', $version)->exists();
        $blockers = [
            'CUTOVER_WRITER_UNIMPLEMENTED_AND_NOT_ARMED',
            'FINANCE_DBA_SIGNOFF_MISSING',
            'GP_GL_PERIOD_CALLBACK_AND_REVERSAL_PARITY_REQUIRED',
        ];
        if (!$linkSchemaReady) $blockers[] = 'PT_GP_LINK_MIGRATION_PENDING';
        if ($linked) $blockers[] = 'PT_GP_VERSION_LINK_ALREADY_EXISTS';
        if (strlen($sourceKey) > 191) $blockers[] = 'SOURCE_KEY_TOO_LONG';
        if (strtoupper((string) $posting->status) !== 'DRAFT') $blockers[] = 'GP_NOT_DRAFT_FOR_CUTOVER';
        if (($parity['findings'] ?? []) !== []) $blockers[] = 'GP_PARITY_FINDINGS_REQUIRE_REVIEW';
        foreach ((array) ($readiness['critical_finance_sources'] ?? []) as $source) {
            if (!($source['source_fingerprint_unchanged'] ?? false)) {
                $blockers[] = 'CRITICAL_FINANCE_SOURCE_DRIFT';
            }
        }

        $plannedJournal = $parity['planned_pt_journal'] ?? null;
        $snapshot = [
            'company_code' => $company,
            'general_posting_id' => (string) $posting->id,
            'posting_version' => $version,
            'source_key' => $sourceKey,
            'source_fingerprint' => (string) $posting->source_fingerprint,
            'journal_date' => (string) $posting->journal_date,
            'business_date' => (string) $posting->business_date,
            'marking' => (string) $posting->marking,
            'candidate_lines' => $plannedJournal['lines'] ?? [],
        ];

        return [
            'contract' => 'ERP-COA-UNIFIED-PT-I04-P05',
            'mode' => 'READ_ONLY_ATOMIC_WRITESET_SIMULATION',
            'status' => 'CUTOVER_NOT_ARMED',
            'company_code' => $company,
            'general_posting_id' => (string) $posting->id,
            'posting_no' => (string) $posting->posting_no,
            'posting_status' => (string) $posting->status,
            'posting_version_proposed' => $version,
            'journal_source_key_proposed' => $sourceKey,
            'proposed_snapshot_sha256' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'planned_pt_journal' => $plannedJournal,
            'atomic_write_set_proposed_only' => [
                'finance_pt_journal_entries' => 'INSERT_DRAFT_THEN_POSTED_IN_SAME_TRANSACTION',
                'finance_pt_journal_lines' => 'INSERT_PT_ACCOUNT_LINES',
                'finance_pt_general_posting_links' => 'INSERT_VERSIONED_GP_TO_PT_JOURNAL_LINK',
                'finance_general_postings' => 'UPDATE_GP_VERSION_AND_STATUS_LAST',
            ],
            'required_transaction_guards' => [
                'LOCK_GP_ROW_AND_RECHECK_STATUS_VERSION_SOURCE_FINGERPRINT',
                'PERIOD_AND_OUTLET_PT_AUTHORIZATION',
                'CALL_ALL_BEFORE_AND_AFTER_GENERAL_POST_MODULE_HOOKS',
                'CHECK_LEGACY_AND_PT_LINK_KEYS_IDEMPOTENTLY',
                'ROLLBACK_ALL_NEW_JOURNAL_LINKS_AND_GP_STATE_ON_ANY_FAILURE',
                'REVERSE_THROUGH_GP_AND_SAME_PT_JOURNAL_ONLY',
            ],
            'link_schema_ready' => $linkSchemaReady,
            'parity_findings' => $parity['findings'] ?? [],
            'blockers' => array_values(array_unique($blockers)),
            'posting_writer_activated' => false,
            'legacy_writer_modified' => false,
            'database_writes' => 0,
            'pt_journal_rows_created' => 0,
            'legacy_journal_rows_deleted' => 0,
        ];
    }
}
