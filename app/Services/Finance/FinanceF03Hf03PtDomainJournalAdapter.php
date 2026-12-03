<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;

/**
 * Typed, company-scoped PT GP -> I11-I18 domain -> PT-journal bridge.
 * Read-only in F03-HF03. Production callbacks / GP writer are UNCHANGED.
 * A legacy FK must never receive the PT journal ID returned by this bridge.
 */
final class FinanceF03Hf03PtDomainJournalAdapter
{
    public const TABLE = 'finance_f03_hf03_pt_domain_journal_refs';

    // Fixed, reviewed source-table whitelist. I13 intentionally has two stages.
    private const SOURCES = [
        'I11' => ['finance_v11_i11_sales_recon_links'],
        'I12' => ['finance_v11_i12_settlements'],
        'I13' => ['finance_v11_i13_payroll_accruals', 'finance_v11_i13_payroll_payments'],
        'I14' => ['finance_v11_i14_events'],
        'I15' => ['finance_v11_i15_events'],
        'I16' => ['finance_v11_i16_events'],
        'I17' => ['finance_v11_i17_events'],
        'I18' => ['finance_v11_i18_events'],
    ];

    public function inspect(string $company, string $postingId): array
    {
        $company = self::company($company);
        $identity = app(FinanceF03Hf02JournalReferenceAdapter::class)->inspect($company, $postingId);
        if (!Schema::hasTable(self::TABLE)) {
            throw new LogicException('F03-HF03 additive migration belum dijalankan.');
        }
        $gp = DB::table('finance_general_postings')->where('id', $postingId)
            ->where('company_code', $company)
            ->first(['id','company_code','source_code','source_fingerprint','status','posting_version']);
        if (!$gp) throw new InvalidArgumentException('General Posting tidak ditemukan dalam PT.');

        $issues = $identity['issues'];
        $domains = [];
        $missingTables = [];
        foreach (self::SOURCES as $module => $tables) {
            foreach ($tables as $table) {
                if (!Schema::hasTable($table)) {
                    $missingTables[] = $table;
                    continue;
                }
                $q = DB::table($table)->where('general_posting_id', $postingId)->limit(2);
                $cols = ['id','general_posting_id','posted_journal_id'];
                if (Schema::hasColumn($table, 'status')) $cols[] = 'status';
                if (Schema::hasColumn($table, 'reversal_journal_id')) $cols[] = 'reversal_journal_id';
                if (Schema::hasColumn($table, 'company_code')) $cols[] = 'company_code';
                if (Schema::hasColumn($table, 'source_fingerprint')) $cols[] = 'source_fingerprint';
                if ($table === 'finance_v11_i11_sales_recon_links') $cols[] = 'reconciliation_id';
                $rows = $q->get($cols);
                if ($rows->count() > 1) $issues[] = 'DUPLICATE_DOMAIN_SOURCE_ROW_'.$module;
                foreach ($rows as $source) {
                    $sourceCompany = $table === 'finance_v11_i11_sales_recon_links'
                        ? DB::table('finance_reconciliations')->where('id', $source->reconciliation_id)->value('company_code')
                        : ($source->company_code ?? null);
                    if ((string) $sourceCompany !== $company) $issues[] = 'DOMAIN_CROSS_COMPANY_OR_SOURCE_MISSING_'.$module;
                    $domains[] = [
                        'module' => $module,
                        'source_table' => $table,
                        'source_row_id' => (string) $source->id,
                        'company_verified' => (string) $sourceCompany === $company,
                        'status' => (string) ($source->status ?? 'LINK_ONLY'),
                        'legacy_posted_journal_id' => $source->posted_journal_id ?: null,
                        'legacy_reversal_journal_id' => $source->reversal_journal_id ?? null,
                        'source_fingerprint' => $source->source_fingerprint ?? null,
                    ];
                }
            }
        }
        if (count($domains) > 1) $issues[] = 'ONE_GP_HAS_MULTIPLE_DOMAIN_SOURCE_ROWS';
        if ($missingTables !== []) $issues[] = 'DOMAIN_SOURCE_TABLE_MISSING';

        // Only sidecars with a genuine composite-FK PT journal ID can appear here.
        $sidecars = DB::table(self::TABLE)->where('company_code', $company)
            ->where('general_posting_id', $postingId)
            ->orderBy('posting_version')->limit(101)->get();
        if ($sidecars->count() > 100) $issues[] = 'PT_DOMAIN_REFERENCE_HISTORY_TRUNCATED';
        $linked = [];
        foreach ($sidecars->take(100) as $row) {
            $matching = array_values(array_filter($domains, static fn ($source) =>
                $source['module'] === $row->module
                && $source['source_table'] === $row->source_table
                && $source['source_row_id'] === $row->source_row_id));
            $ledger = array_values(array_filter($identity['references'], static fn ($ref) =>
                $ref['ledger_system'] === FinanceF03Hf02JournalReferenceAdapter::PT
                && $ref['posting_version'] === (int) $row->posting_version
                && $ref['journal_entry_id'] === (string) $row->journal_entry_id));
            $journal = DB::table('finance_pt_journal_entries')->where('company_code', $company)
                ->where('id', $row->journal_entry_id)->first(['id','journal_no','status','snapshot_sha256']);
            $verified = count($matching) === 1 && count($ledger) === 1
                && ($ledger[0]['safe_for_pt_fk'] ?? false)
                && $journal !== null
                && (string) $row->journal_no === (string) $journal->journal_no
                && (string) $row->source_fingerprint === (string) $gp->source_fingerprint
                && hash_equals((string) $row->source_snapshot_sha256, (string) $journal->snapshot_sha256)
                && in_array((string) $row->status, ['POSTED','REVERSED'], true);
            if (count($matching) === 1
                && ($matching[0]['legacy_posted_journal_id'] !== null
                    || $matching[0]['legacy_reversal_journal_id'] !== null)) {
                $issues[] = 'PT_DOMAIN_REF_MIXED_WITH_LEGACY_JOURNAL_ID';
                $verified = false;
            }
            if ($row->status === 'POSTED' && $journal?->status !== 'POSTED') $verified = false;
            if ($row->status === 'REVERSED' && !$row->reversal_journal_id) $verified = false;
            if ($row->reversal_journal_id) {
                $reversed = DB::table('finance_pt_journal_entries')->where('company_code', $company)
                    ->where('id', $row->reversal_journal_id)->exists();
                if (!$reversed) $verified = false;
            }
            if (!$verified) $issues[] = 'PT_DOMAIN_REF_LEDGER_SOURCE_OR_STATUS_MISMATCH';
            $linked[] = [
                'module' => $row->module,
                'source_table' => $row->source_table,
                'source_row_id' => $row->source_row_id,
                'posting_version' => (int) $row->posting_version,
                'status' => $row->status,
                'pt_journal_id' => $row->journal_entry_id,
                'pt_reversal_journal_id' => $row->reversal_journal_id,
                'pt_fk_and_lineage_verified' => $verified,
            ];
        }
        if ($domains !== [] && ($identity['current_version_reference']['ledger_system'] ?? '') === FinanceF03Hf02JournalReferenceAdapter::PT
            && (string) $gp->status === 'POSTED'
            && !array_filter($linked, static fn ($row) => $row['posting_version'] === (int) $gp->posting_version && $row['status'] === 'POSTED')) {
            $issues[] = 'PT_POSTED_GP_WITHOUT_ACTIVE_DOMAIN_LINK';
        }

        return [
            'contract' => 'ERP-FIX-FINANCE-F03-HF03',
            'mode' => 'READ_ONLY_DOMAIN_FK_MIGRATION_PREFLIGHT',
            'status' => $issues === [] ? 'PT_DOMAIN_FK_SCHEMA_READY_DISPATCH_LOCKED' : 'PT_DOMAIN_FK_REVIEW_REQUIRED_DISPATCH_LOCKED',
            'company_code' => $company,
            'general_posting_id' => $postingId,
            'gp_status' => (string) $gp->status,
            'gp_posting_version' => (int) $gp->posting_version,
            'domain_sources' => $domains,
            'registered_domain_source_tables' => self::SOURCES,
            'missing_source_tables' => $missingTables,
            'typed_pt_domain_references' => $linked,
            'gp_journal_identity' => $identity,
            'findings' => array_values(array_unique($issues)),
            'legacy_fk_columns_migrated_or_dropped' => 0,
            'pt_callback_dispatch_enabled' => false,
            'single_writer_gate' => 'LOCKED',
            'database_writes' => 0,
            'gl_posted' => false,
        ];
    }

    /**
     * Dedicated PT-only consumer. Never joins the old journal entries/lines.
     * This is a future reader building block, not wired into I12/I17 yet.
     */
    public function readPtJournalLines(string $company, string $module, string $sourceRowId, int $version): array
    {
        $company = self::company($company);
        if (!isset(self::SOURCES[$module]) || $version < 1
            || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $sourceRowId)) {
            throw new InvalidArgumentException('Source module, ID, atau posting version tidak valid.');
        }
        if (!Schema::hasTable(self::TABLE)) throw new LogicException('PT domain FK schema belum ada.');
        $link = DB::table(self::TABLE)->where('company_code', $company)->where('module', $module)
            ->where('source_row_id', $sourceRowId)->where('posting_version', $version)
            ->where('status', 'POSTED')->first();
        if (!$link) throw new LogicException('PT domain link POSTED tidak ditemukan; fallback ke jurnal legacy dilarang.');
        $state = $this->inspect($company, (string) $link->general_posting_id);
        if ($state['findings'] !== [] || !array_filter($state['typed_pt_domain_references'], static fn ($row) =>
            $row['posting_version'] === $version && $row['module'] === $module
            && $row['source_row_id'] === $sourceRowId && $row['pt_fk_and_lineage_verified'])) {
            throw new LogicException('PT domain link belum terverifikasi.');
        }
        $rows = DB::table('finance_pt_journal_lines')
            ->where('company_code', $company)->where('journal_entry_id', $link->journal_entry_id)
            ->orderBy('line_no')->limit(101)->get(['line_no','company_coa_id','debit','credit']);
        if ($rows->count() < 2 || $rows->count() > 100) throw new LogicException('PT journal line count invalid.');
        return $rows->map(static fn ($row) => (array) $row)->all();
    }

    /** Unarmed. Never call the legacy I11-I18 hooks with a PT journal ID. */
    public function dispatchPtCallbacks(): never
    {
        (new PtSingleWriterCutoverLockedGate())->assertCanSwitchWriter();
        throw new LogicException('PT callback writes require separate production transaction/consumer approval.');
    }

    private static function company(string $value): string
    {
        $company = strtoupper(trim($value));
        if (!in_array($company, ['BKJB','MDMF','APB'], true)) {
            throw new InvalidArgumentException('Company scope hanya BKJB/MDMF/APB.');
        }
        return $company;
    }
}
