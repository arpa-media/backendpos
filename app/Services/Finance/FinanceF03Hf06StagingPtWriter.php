<?php

namespace App\Services\Finance;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * EXPLICIT CLI ONLY: isolated staging OR explicitly opted-in local pos_jaya test writer.
 * Never registered in FinanceGeneralPostingService, never a production cutover.
 * Legacy journal/FK columns remain unchanged. Explicit F15-A local-only
 * callback flags may atomically update native domain status alongside PT GL.
 */
final class FinanceF03Hf06StagingPtWriter
{
    private const PERIODS = 'finance_v1_i06_period_controls';
    private const PERIOD_EVENTS = 'finance_f03_hf06_period_events';
    private const SNAPSHOTS = 'finance_f03_gp_v11_draft_lines';

    public function assertStaging(string $expectedDatabase, bool $allowLocalPosJaya = false): array
    {
        $connection = DB::connection();
        $actual = (string) $connection->getDatabaseName();
        $environment = (string) app()->environment();
        $sameDatabase = $expectedDatabase !== '' && hash_equals($actual, $expectedDatabase);
        $stagingLane = $sameDatabase
            && in_array($environment, ['staging','testing','local'], true)
            && (bool) preg_match('/^[a-zA-Z0-9_]+(?:_staging|_stage|_test|_testing|_uat)$/iD', $actual);
        // The local exception requires all four independent signals. Merely using
        // --expected-db=pos_jaya MUST NOT authorize a database write.
        $localLane = $sameDatabase && $allowLocalPosJaya && $environment === 'local'
            && $actual === 'pos_jaya' && $connection->getDriverName() === 'mysql'
            && in_array(strtolower(trim((string) $connection->getConfig('host'))),
                ['localhost', '127.0.0.1', '::1'], true);
        if (!$stagingLane && !$localLane) {
            throw new LogicException('TEST_DB_ONLY: staging suffix DB atau APP_ENV=local + MySQL loopback + --expected-db=pos_jaya + --allow-local-pos-jaya wajib. APP_ENV=production selalu ditolak.');
        }
        foreach ([self::PERIODS,self::PERIOD_EVENTS,self::SNAPSHOTS,
            'finance_general_postings','finance_v11_company_coas','finance_pt_journal_entries',
            'finance_pt_journal_lines','finance_pt_general_posting_links',
            'finance_f03_hf03_pt_domain_journal_refs'] as $table) {
            if (!Schema::hasTable($table)) throw new LogicException('Tabel prasyarat staging tidak tersedia: '.$table);
        }
        return ['environment' => $environment, 'database' => $actual,
            'test_database_lane' => $localLane ? 'LOCAL_POS_JAYA' : 'ISOLATED_STAGING',
            'nonproduction_gate' => true];
    }

    public function plan(string $company, string $action, array $opts): array
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, ['BKJB','MDMF'], true)) throw new InvalidArgumentException('Writer F03 staging hanya BKJB/MDMF.');
        $action = strtolower(trim($action));
        if (!in_array($action, ['period-open','period-lock','post','reverse'], true)) {
            throw new InvalidArgumentException('Pilih period-open, period-lock, post atau reverse.');
        }
        $testGate = $this->assertStaging((string) ($opts['expected_db'] ?? ''),
            ($opts['allow_local_pos_jaya'] ?? false) === true);
        $isLocal = $testGate['test_database_lane'] === 'LOCAL_POS_JAYA';
        $evidence = [];
        if (str_starts_with($action, 'period-')) {
            $month = trim((string) ($opts['period'] ?? ''));
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)) {
                throw new InvalidArgumentException('Periode wajib YYYY-MM.');
            }
            $row = DB::table(self::PERIODS)->where('company_code', $company)
                ->where('period_ym', $month)->first(['id','is_locked','approval_reference']);
            $nextLocked = $action === 'period-lock';
            $already = $row !== null && (bool) $row->is_locked === $nextLocked
                && mb_strlen(trim((string) $row->approval_reference)) >= 10;
            $evidence = ['period_ym' => $month, 'prior_is_locked' => $row ? (bool) $row->is_locked : null,
                'prior_approval_reference' => $row?->approval_reference,
                'next_is_locked' => $nextLocked, 'idempotent' => $already];
        } else {
            $gpId = strtoupper(trim((string) ($opts['posting'] ?? '')));
            if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $gpId)) {
                throw new InvalidArgumentException('Gunakan ULID GP yang sah.');
            }
            $gp = DB::table('finance_general_postings')->where('company_code', $company)
                ->where('id', $gpId)->first();
            if (!$gp) throw new InvalidArgumentException('GP bukan milik PT yang dipilih.');
            $identity = app(FinanceF03Hf02JournalReferenceAdapter::class)->inspect($company, $gpId);
            $domain = app(FinanceF03Hf03PtDomainJournalAdapter::class)->inspect($company, $gpId);
            $issues = array_merge($identity['issues'], $domain['findings']);
            if (count($domain['domain_sources']) > 1) $issues[] = 'MULTIPLE_DOMAIN_SOURCES';
            foreach ($domain['domain_sources'] as $source) {
                if (!$source['company_verified'] || $source['legacy_posted_journal_id'] || $source['legacy_reversal_journal_id']) {
                    $issues[] = 'DOMAIN_LEGACY_OR_CROSS_PT_REFERENCE';
                }
                if ($action === 'post' && !in_array($source['status'], ['DRAFT','LINK_ONLY'], true)) {
                    $issues[] = 'DOMAIN_SOURCE_ALREADY_ACTIVE_OR_UNKNOWN_STATUS';
                }
                if ($action === 'post' && DB::table('finance_f03_hf03_pt_domain_journal_refs')
                    ->where('company_code', $company)->where('source_table', $source['source_table'])
                    ->where('source_row_id', $source['source_row_id'])
                    ->where('status', 'POSTED')->exists()) {
                    $issues[] = 'DOMAIN_SOURCE_ALREADY_HAS_ACTIVE_PT_JOURNAL';
                }
                if ($action === 'post' && $source['module'] === 'I11') {
                    $recon = DB::table('finance_v11_i11_sales_recon_links')
                        ->where('id', $source['source_row_id'])->first(['reconciliation_id','marking']);
                    if ($recon && DB::table('finance_reconciliation_postings')
                        ->where('reconciliation_id', $recon->reconciliation_id)
                        ->where('marking', $recon->marking)
                        ->whereNull('reversal_journal_id')->exists()) {
                        $issues[] = 'I11_LEGACY_RECONCILIATION_POSTING_STILL_ACTIVE';
                    }
                }
            }
            if ($action === 'post') {
                // S02-HF05: only the explicit local dummy I20 pilot can move
                // a fully reversed V1 to a NEW, immutable PT V2 journal.
                // Never reset V1, accept legacy links, or extend live cutover.
                $from = (int) $gp->posting_version;
                $repostV2 = $isLocal && !empty($opts['f15a_hf07_hf01_i20_dummy']) && $from === 1;
                $repostProof = null;
                if ($repostV2) {
                    try {
                        $repostProof = app(ErpBoSimplifyS02Hf05RepostEvidence::class)->inspect($gp, $identity);
                    } catch (\InvalidArgumentException|\LogicException $error) {
                        $issues[] = 'V2_PREVIOUS_JOURNAL_NOT_FULLY_REVERSED: '.$error->getMessage();
                    }
                } else {
                    if ($from !== 0) $issues[] = 'GP_NOT_ZERO_VERSION_DRAFT';
                    if ($identity['references'] !== []) $issues[] = 'GP_HAS_EXISTING_JOURNAL_HISTORY';
                }
                if ($gp->status !== 'DRAFT') $issues[] = 'GP_NOT_DRAFT';
                $frozen = $this->frozenLines($gp);
                $journalDate = (string) $gp->journal_date;
                $businessDate = (string) $gp->business_date;
                $version = $from + 1;
                $journalKey = 'GENERAL:'.(string) $gp->source_key.':V'.$version;
                $evidence = ['gp_id' => $gpId, 'gp_status' => (string) $gp->status,
                    'source_fingerprint' => (string) $gp->source_fingerprint,
                    'posting_version_from' => $from, 'posting_version_to' => $version,
                    'journal_source_key' => $journalKey, 'journal_date' => $journalDate,
                    'business_date' => $businessDate, 'frozen_snapshot_sha256' => $frozen['sha256'],
                    'line_count' => count($frozen['lines']), 'debit' => $frozen['debit'],
                    'credit' => $frozen['credit'], 'lines' => $frozen['lines'],
                    'repost_v2_evidence' => $repostProof,
                    'domain_sources' => $domain['domain_sources'], 'domain_findings' => $issues];
            } else {
                $journalDate = trim((string) ($opts['journal_date'] ?? ''));
                self::assertDate($journalDate);
                $businessDate = $journalDate;
                if ($gp->status !== 'POSTED' || (int) $gp->posting_version < 1) $issues[] = 'GP_NOT_POSTED';
                $active = $identity['current_version_reference'];
                if (!$active || $active['ledger_system'] !== FinanceF03Hf02JournalReferenceAdapter::PT
                    || !$active['safe_for_pt_fk'] || $active['journal_status'] !== 'POSTED') {
                    $issues[] = 'NO_ACTIVE_PT_JOURNAL_FOR_REVERSAL';
                }
                // Domain reversal requires an explicit F15-A-HF01 local-only
                // callback contract. Never silently allow the historical CLI
                // to reverse a domain GP without restoring its lifecycle.
                if ($domain['domain_sources'] !== [] && empty($opts['f15a_hf01_domain'])
                    && empty($opts['f15a_hf02_domain']) && empty($opts['f15a_hf03_domain'])
                    && empty($opts['f15a_hf04_domain'])) {
                    $issues[] = 'DOMAIN_REVERSAL_DEPENDENCY_NOT_CERTIFIED';
                }
                $journalKey = 'GENERAL_REV:'.(string) $gp->source_key.':V'.(int) $gp->posting_version;
                $original = $active ? DB::table('finance_pt_journal_entries')
                    ->where('company_code', $company)->where('id', $active['journal_entry_id'])->first() : null;
                if (!$original || $original->reversal_journal_id) $issues[] = 'ORIGINAL_PT_JOURNAL_ALREADY_REVERSED_OR_MISSING';
                $lines = $original ? DB::table('finance_pt_journal_lines')->where('company_code', $company)
                    ->where('journal_entry_id', $original->id)->orderBy('line_no')->limit(101)->get() : collect();
                if ($lines->count() < 2 || $lines->count() > 100) $issues[] = 'ORIGINAL_PT_LINE_COUNT_INVALID';
                $reverse = $lines->map(static fn ($line) => [
                    'line_no' => (int) $line->line_no, 'company_code' => $company,
                    'company_coa_id' => (string) $line->company_coa_id,
                    'account_code' => (string) $line->account_code, 'account_name' => (string) $line->account_name,
                    'account_type' => (string) $line->account_type, 'normal_balance' => (string) $line->normal_balance,
                    'debit' => (string) $line->credit, 'credit' => (string) $line->debit,
                    'description' => 'Reversal staging: '.(string) ($line->description ?? ''),
                ])->all();
                $evidence = ['gp_id' => $gpId, 'gp_status' => (string) $gp->status,
                    'source_fingerprint' => (string) $gp->source_fingerprint,
                    'posting_version_from' => (int) $gp->posting_version,
                    'posting_version_to' => (int) $gp->posting_version,
                    'journal_source_key' => $journalKey, 'journal_date' => $journalDate,
                    'business_date' => $businessDate, 'original_pt_journal_id' => $original?->id,
                    'line_count' => count($reverse), 'debit' => $original?->total_credit,
                    'credit' => $original?->total_debit, 'lines' => $reverse,
                    'domain_sources' => $domain['domain_sources'], 'domain_findings' => $issues];
            }
            if (!empty($opts['f15a_hf07_hf01_i20_dummy'])) {
                if ($domain['domain_sources'] !== [] || !empty($opts['f15a_hf01_domain'])
                    || !empty($opts['f15a_hf02_domain']) || !empty($opts['f15a_hf03_domain'])
                    || !empty($opts['f15a_hf04_domain'])) {
                    $issues[] = 'I20_DUMMY_MUST_NOT_DISPATCH_I11_I18_DOMAIN_CALLBACK';
                } else {
                    try {
                        $evidence['f15a_hf07_hf01_i20_dummy'] = app(FinanceF15AHf07Hf01I20DummyEvidenceService::class)
                            ->inspect($gp, $action);
                    } catch (\InvalidArgumentException|\LogicException $error) {
                        $issues[] = 'F15A_HF07_HF01_I20_DUMMY_SOURCE_NOT_READY: '.$error->getMessage();
                    }
                }
            }
            if ($domain['domain_sources'] !== []) {
                $callbackFlagCount = count(array_filter([
                    !empty($opts['f15a_hf01_domain']), !empty($opts['f15a_hf02_domain']),
                    !empty($opts['f15a_hf03_domain']), !empty($opts['f15a_hf04_domain']),
                ]));
                if ($callbackFlagCount > 1) {
                    $issues[] = 'MULTIPLE_LOCAL_DOMAIN_CALLBACK_FLAGS';
                } elseif (!empty($opts['f15a_hf04_domain'])) {
                    try {
                        $evidence['f15a_hf04_domain_callback'] = app(FinanceF15AHf04StockHppLifecycleService::class)
                            ->preview($gp, $domain, $action);
                    } catch (\InvalidArgumentException|\LogicException $error) {
                        $issues[] = 'F15A_HF04_DOMAIN_VALIDATION_FAILED: '.$error->getMessage();
                    }
                } elseif (!empty($opts['f15a_hf03_domain'])) {
                    try {
                        $evidence['f15a_hf03_domain_callback'] = app(FinanceF15AHf03PayrollPurchasingLifecycleService::class)
                            ->preview($gp, $domain, $action);
                    } catch (\InvalidArgumentException|\LogicException $error) {
                        $issues[] = 'F15A_HF03_DOMAIN_VALIDATION_FAILED: '.$error->getMessage();
                    }
                } elseif (!empty($opts['f15a_hf02_domain'])) {
                    try {
                        $evidence['f15a_hf02_domain_callback'] = app(FinanceF15AHf02SalesSettlementLifecycleService::class)
                            ->preview($gp, $domain, $action);
                    } catch (\InvalidArgumentException|\LogicException $error) {
                        $issues[] = 'F15A_HF02_DOMAIN_VALIDATION_FAILED: '.$error->getMessage();
                    }
                } elseif (empty($opts['f15a_hf01_domain'])) {
                    $issues[] = 'DOMAIN_POST_REQUIRES_ATOMIC_PT_CALLBACK';
                } else {
                    try {
                        $evidence['f15a_hf01_domain_callback'] = app(FinanceF15AHf01PtDomainLifecycleService::class)
                            ->preview($gp, $domain, $action);
                    } catch (\InvalidArgumentException|\LogicException $error) {
                        $issues[] = 'F15A_HF01_DOMAIN_VALIDATION_FAILED: '.$error->getMessage();
                    }
                }
            } elseif (!empty($opts['f15a_hf01_domain']) || !empty($opts['f15a_hf02_domain'])
                || !empty($opts['f15a_hf03_domain']) || !empty($opts['f15a_hf04_domain'])) {
                $issues[] = 'F15A_DOMAIN_SOURCE_REQUIRED';
            }
            if (strlen($journalKey) > 191) $issues[] = 'JOURNAL_SOURCE_KEY_TOO_LONG';
            if (DB::table('finance_pt_journal_entries')->where('company_code', $company)
                ->where('source_key', $journalKey)->exists()) $issues[] = 'PT_JOURNAL_SOURCE_KEY_ALREADY_USED';
            if (DB::table('finance_journal_entries')->where('company_code', $company)
                ->where('source_key', $journalKey)->exists()) $issues[] = 'LEGACY_JOURNAL_SOURCE_KEY_ALREADY_USED';
            $periods = $this->periodStatus($company, $businessDate, $journalDate);
            if (!$periods['all_explicit_open_with_approval']) $issues[] = 'ACCOUNTING_PERIOD_MISSING_LOCKED_OR_NOT_APPROVED';
            $evidence['periods'] = $periods;
            $evidence['domain_findings'] = array_values(array_unique($issues));
        }
        $hashInput = ['contract' => 'ERP-FIX-FINANCE-F03-HF06', 'test_gate' => $testGate, 'company' => $company,
            'action' => $action, 'evidence' => $evidence];
        $sha = hash('sha256', json_encode($hashInput, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $blockers = $evidence['domain_findings'] ?? [];
        return ['contract' => 'ERP-FIX-FINANCE-F03-HF06-HF01',
            'mode' => $isLocal ? 'LOCAL_READ_ONLY_PLAN' : 'STAGING_READ_ONLY_PLAN',
            'status' => $blockers === []
                ? ($isLocal ? 'LOCAL_PLAN_READY_NOT_APPLIED' : 'STAGING_PLAN_READY_NOT_APPLIED')
                : ($isLocal ? 'LOCAL_PLAN_BLOCKED' : 'STAGING_PLAN_BLOCKED'),
            'action' => $action, 'company_code' => $company, 'plan_sha256' => $sha,
            'test_gate' => $testGate, 'evidence' => $evidence, 'blockers' => $blockers, 'database_writes' => 0,
            'gl_posted' => false, 'production_writer_armed' => false];
    }

    /** Cannot be invoked without a transactionally repeated plan SHA + operator ACK. */
    public function apply(string $company, string $action, array $options, string $expectedSha, string $ack, string $actor): array
    {
        $company = strtoupper(trim($company));
        $action = strtolower(trim($action));
        $testGate = $this->assertStaging((string) ($options['expected_db'] ?? ''),
            ($options['allow_local_pos_jaya'] ?? false) === true);
        $isLocal = $testGate['test_database_lane'] === 'LOCAL_POS_JAYA';
        $requiredAck = match ($action) {
            'period-open' => $isLocal ? 'OPEN_LOCAL_POS_JAYA_PERIOD_ONLY' : 'OPEN_STAGING_PERIOD_ONLY',
            'period-lock' => $isLocal ? 'LOCK_LOCAL_POS_JAYA_PERIOD_ONLY' : 'LOCK_STAGING_PERIOD_ONLY',
            'post' => $isLocal ? 'POST_LOCAL_POS_JAYA_PT_JOURNAL_ONLY' : 'POST_STAGING_PT_JOURNAL_ONLY',
            'reverse' => $isLocal ? 'REVERSE_LOCAL_POS_JAYA_PT_JOURNAL_ONLY' : 'REVERSE_STAGING_PT_JOURNAL_ONLY',
            default => throw new InvalidArgumentException('Action tidak dikenal.'),
        };
        if ($ack !== $requiredAck || !preg_match('/^[0-9a-f]{64}$/iD', $expectedSha)
            || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $actor)
            || !DB::table('users')->where('id', $actor)->exists()) {
            throw new LogicException('Explicit ACK, plan SHA dan actor ID existing wajib untuk APPLY staging.');
        }
        $approval = trim((string) ($options['approval'] ?? ''));
        if (mb_strlen($approval) < 10 || mb_strlen($approval) > 180) {
            throw new InvalidArgumentException('Referensi approval staging 10–180 karakter diperlukan.');
        }
        return DB::transaction(function () use ($company, $action, $options, $expectedSha, $actor, $approval, $isLocal): array {
            if (in_array($action, ['post','reverse'], true)) {
                $gp = DB::table('finance_general_postings')->where('company_code', $company)
                    ->where('id', (string) $options['posting'])->lockForUpdate()->first();
                if (!$gp) throw new LogicException('GP hilang saat lock transaksi.');
                if (!empty($options['f15a_hf01_domain'])) {
                    // Serialize changes to the domain event with the GP writer.
                    DB::table('finance_v11_i18_events')->where('general_posting_id', $gp->id)
                        ->lockForUpdate()->get(['id']);
                }
                if (!empty($options['f15a_hf02_domain'])) {
                    // Native source state is locked before re-planning and inserting PT rows.
                    if ($gp->source_code === 'ERP11_PENJUALAN') {
                        $links = DB::table('finance_v11_i11_sales_recon_links')
                            ->where('general_posting_id', $gp->id)->lockForUpdate()->get();
                        if ($links->count() !== 1) throw new LogicException('I11 domain source count changed.');
                        DB::table('finance_reconciliations')->where('id', $links[0]->reconciliation_id)
                            ->lockForUpdate()->first();
                    } elseif ($gp->source_code === 'ERP11_SETTLEMENT') {
                        $batch = DB::table('finance_v11_i12_settlements')
                            ->where('general_posting_id', $gp->id)->lockForUpdate()->first();
                        if (!$batch) throw new LogicException('I12 source batch changed.');
                        $sourceIds = DB::table('finance_f07_settlement_draft_allocations')
                            ->where('settlement_id', $batch->id)->orderBy('source_general_posting_id')
                            ->pluck('source_general_posting_id')->unique()->all();
                        DB::table('finance_general_postings')->whereIn('id', $sourceIds)
                            ->orderBy('id')->lockForUpdate()->get(['id']);
                    }
                }
                if (!empty($options['f15a_hf03_domain'])) {
                    // Serialize I13/I14 source and upstream business status with GP;
                    // never lock/write legacy journal FKs.
                    foreach (['finance_v11_i13_payroll_accruals',
                        'finance_v11_i13_payroll_payments','finance_v11_i14_events'] as $table) {
                        DB::table($table)->where('general_posting_id',$gp->id)->lockForUpdate()->get(['id']);
                    }
                }
                if (!empty($options['f15a_hf04_domain'])) {
                    // The domain event and the upstream business source must be
                    // stable while the PT header/lines, GP and sidecar commit.
                    foreach (['finance_v11_i16_events','finance_v11_i17_events'] as $table) {
                        DB::table($table)->where('general_posting_id',$gp->id)->lockForUpdate()->get(['id']);
                    }
                }
                if (!empty($options['f15a_hf07_hf01_i20_dummy'])) {
                    // Guard original Purchasing I20B/C/D source and all economic
                    // legs inside the same transaction before exact-SHA replan.
                    $proof = app(FinanceF15AHf07Hf01I20DummyEvidenceService::class);
                    $requestId = $proof->requestId($gp);
                    if (!$requestId) throw new LogicException('I20 dummy source link disappeared during lock.');
                    DB::table('pur_v2_requests')->where('id',$requestId)->lockForUpdate()->first();
                    foreach (['erp_ra_i20b_po_accrual_links','erp_ra_i20c_transfer_gp_links',
                        'erp_ra_i20d_gp_links'] as $table) {
                        DB::table($table)->where('request_id',$requestId)->lockForUpdate()->get(['id']);
                    }
                    DB::table('pur_v2_purchase_orders')->where('request_id',$requestId)
                        ->lockForUpdate()->get(['id']);
                    DB::table('pur_v2_disbursements')->where('request_id',$requestId)
                        ->lockForUpdate()->get(['id']);
                    DB::table('erp_ra_i20e_gp_controls')->where('request_id',$requestId)
                        ->lockForUpdate()->get(['id']);
                    DB::table('erp_ra_i20f_post_signoffs')->where('request_id',$requestId)
                        ->lockForUpdate()->get(['id']);
                    DB::table('finance_v11_i14_events')->where('request_id',$requestId)
                        ->lockForUpdate()->get(['id']);
                    $related = [];
                    foreach (['erp_ra_i20b_po_accrual_links','erp_ra_i20c_transfer_gp_links',
                        'erp_ra_i20d_gp_links'] as $table) {
                        $related = array_merge($related,DB::table($table)->where('request_id',$requestId)
                            ->pluck('general_posting_id')->all());
                    }
                    sort($related);
                    DB::table('finance_general_postings')->whereIn('id',array_unique($related))
                        ->orderBy('id')->lockForUpdate()->get(['id']);
                }
                $date = $action === 'post' ? (string) $gp->journal_date
                    : (string) ($options['journal_date'] ?? '');
                self::assertDate($date);
                $businessDate = $action === 'post' ? (string) $gp->business_date : $date;
                $months = array_values(array_unique([substr($businessDate, 0, 7), substr($date, 0, 7)]));
                sort($months);
                DB::table(self::PERIODS)->where('company_code', $company)
                    ->whereIn('period_ym', $months)->orderBy('period_ym')->lockForUpdate()->get();
                if ($action === 'post') {
                    $coaIds = DB::table(self::SNAPSHOTS)->where('general_posting_id', $gp->id)
                        ->pluck('company_coa_id')->unique()->all();
                    DB::table('finance_v11_company_coas')->where('company_code', $company)
                        ->whereIn('id', $coaIds)->orderBy('id')->lockForUpdate()->get();
                }
            } else {
                DB::table(self::PERIODS)->where('company_code', $company)
                    ->where('period_ym', (string) $options['period'])->lockForUpdate()->first();
            }
            $plan = $this->plan($company, $action, $options);
            if ($plan['blockers'] !== [] || !hash_equals($plan['plan_sha256'], strtolower($expectedSha))) {
                throw new LogicException('Plan SHA/status/period berubah. Preview ulang; tidak ada write.');
            }
            $data = $plan['evidence']; $now = now(); $writes = 0;
            if (str_starts_with($action, 'period-')) {
                if ($data['idempotent']) return array_replace($plan,
                    ['status' => $isLocal ? 'LOCAL_PERIOD_ALREADY_IN_DESIRED_STATE'
                        : 'STAGING_PERIOD_ALREADY_IN_DESIRED_STATE', 'database_writes' => 0]);
                $previous = DB::table(self::PERIODS)->where('company_code', $company)
                    ->where('period_ym', $data['period_ym'])->first();
                if ($previous) {
                    DB::table(self::PERIODS)->where('id', $previous->id)->update([
                        'is_locked' => $data['next_is_locked'], 'approval_reference' => $approval,
                        'updated_by_user_id' => $actor, 'updated_at' => $now]);
                } else {
                    DB::table(self::PERIODS)->insert([
                        'id' => (string) Str::ulid(), 'company_code' => $company,
                        'period_ym' => $data['period_ym'], 'is_locked' => $data['next_is_locked'],
                        'approval_reference' => $approval, 'updated_by_user_id' => $actor,
                        'created_at' => $now, 'updated_at' => $now]);
                }
                DB::table(self::PERIOD_EVENTS)->insert([
                    'id' => (string) Str::ulid(), 'company_code' => $company,
                    'period_ym' => $data['period_ym'], 'previous_is_locked' => $data['prior_is_locked'],
                    'new_is_locked' => $data['next_is_locked'], 'approval_reference' => $approval,
                    'actor_user_id' => $actor, 'plan_sha256' => $plan['plan_sha256'],
                    'created_at' => $now]);
                return array_replace($plan,
                    ['status' => $isLocal ? 'LOCAL_PERIOD_TRANSITION_RECORDED'
                        : 'STAGING_PERIOD_TRANSITION_RECORDED', 'database_writes' => 2]);
            }
            $gpId = (string) $data['gp_id'];
            $journalId = (string) Str::ulid();
            $journalNo = 'STG-'.strtoupper($company).'-'.str_replace('-', '', $data['journal_date']).'-'.substr($journalId, -10);
            $snapshotSha = $action === 'post' ? $data['frozen_snapshot_sha256']
                : hash('sha256', json_encode(['reversal_of' => $data['original_pt_journal_id'],
                    'lines' => $data['lines']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            DB::table('finance_pt_journal_entries')->insert([
                'id' => $journalId, 'company_code' => $company, 'journal_no' => $journalNo,
                'journal_date' => $data['journal_date'], 'business_date' => $data['business_date'],
                'outlet_id' => DB::table('finance_general_postings')->where('id', $gpId)->value('outlet_id'),
                'marking' => (string) DB::table('finance_general_postings')->where('id', $gpId)->value('marking'),
                'source_type' => $action === 'post' ? 'GENERAL' : 'GENERAL_REVERSAL',
                'source_id' => $gpId, 'source_key' => $data['journal_source_key'],
                'reference_no' => null, 'description' => 'F03-HF06 test-db '.$action.' (NOT PRODUCTION)',
                'status' => 'POSTED', 'total_debit' => $data['debit'], 'total_credit' => $data['credit'],
                'reversal_of_journal_id' => $action === 'reverse' ? $data['original_pt_journal_id'] : null,
                'reversal_journal_id' => null, 'snapshot_sha256' => $snapshotSha,
                'posted_at' => $now, 'posted_by_user_id' => $actor, 'created_by_user_id' => $actor,
                'created_at' => $now, 'updated_at' => $now]);
            $writes++;
            foreach ($data['lines'] as $line) {
                DB::table('finance_pt_journal_lines')->insert($line + [
                    'id' => (string) Str::ulid(), 'journal_entry_id' => $journalId,
                    'created_at' => $now, 'updated_at' => $now]);
                $writes++;
            }
            if ($action === 'post') {
                DB::table('finance_pt_general_posting_links')->insert([
                    'id' => (string) Str::ulid(), 'company_code' => $company,
                    'general_posting_id' => $gpId, 'posting_version' => $data['posting_version_to'],
                    'journal_entry_id' => $journalId, 'source_key' => $data['journal_source_key'],
                    'source_snapshot_sha256' => $snapshotSha, 'committed_at' => $now,
                    'created_at' => $now, 'updated_at' => $now]);
                $writes++;
                $updated = DB::table('finance_general_postings')->where('company_code', $company)
                    ->where('id', $gpId)->where('status', 'DRAFT')
                    ->where('posting_version', $data['posting_version_from'])
                    ->where('source_fingerprint', $data['source_fingerprint'])
                    ->update(['status' => 'POSTED', 'posting_version' => $data['posting_version_to'], 'posted_at' => $now,
                        'posted_by_user_id' => $actor, 'updated_by_user_id' => $actor, 'updated_at' => $now]);
                if ($updated !== 1) throw new LogicException('GP compare-and-swap gagal; rollback.');
                $writes++;
                if (count($data['domain_sources']) === 1) {
                    $source = $data['domain_sources'][0];
                    DB::table('finance_f03_hf03_pt_domain_journal_refs')->insert([
                        'id' => (string) Str::ulid(), 'company_code' => $company,
                        'general_posting_id' => $gpId, 'posting_version' => $data['posting_version_to'],
                        'module' => $source['module'], 'source_table' => $source['source_table'],
                        'source_row_id' => $source['source_row_id'], 'journal_entry_id' => $journalId,
                        'journal_no' => $journalNo, 'status' => 'POSTED',
                        'source_fingerprint' => $data['source_fingerprint'],
                        'source_snapshot_sha256' => $snapshotSha,
                        'posted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
                    $writes++;
                }
                if (!empty($options['f15a_hf01_domain'])) {
                    app(FinanceF15AHf01PtDomainLifecycleService::class)
                        ->afterPost(DB::table('finance_general_postings')->where('id', $gpId)->first(), $journalId);
                    $writes++;
                } elseif (!empty($options['f15a_hf02_domain'])) {
                    app(FinanceF15AHf02SalesSettlementLifecycleService::class)
                        ->afterPost(DB::table('finance_general_postings')->where('id', $gpId)->first(), $journalId);
                    $writes++;
                } elseif (!empty($options['f15a_hf03_domain'])) {
                    app(FinanceF15AHf03PayrollPurchasingLifecycleService::class)
                        ->afterPost(DB::table('finance_general_postings')->where('id',$gpId)->first(), $journalId);
                    $writes++;
                } elseif (!empty($options['f15a_hf04_domain'])) {
                    app(FinanceF15AHf04StockHppLifecycleService::class)
                        ->afterPost(DB::table('finance_general_postings')->where('id',$gpId)->first(), $journalId);
                    $writes++;
                }
            } else {
                $updated = DB::table('finance_pt_journal_entries')->where('company_code', $company)
                    ->where('id', $data['original_pt_journal_id'])->whereNull('reversal_journal_id')
                    ->update(['reversal_journal_id' => $journalId, 'updated_at' => $now]);
                if ($updated !== 1) throw new LogicException('Original PT journal reversal collision; rollback.');
                $writes++;
                $updated = DB::table('finance_general_postings')->where('company_code', $company)
                    ->where('id', $gpId)->where('status', 'POSTED')
                    ->where('posting_version', $data['posting_version_from'])
                    ->where('source_fingerprint', $data['source_fingerprint'])
                    ->update(['status' => 'DRAFT', 'posted_at' => null, 'posted_by_user_id' => null,
                        'reopened_at' => $now, 'reopened_by_user_id' => $actor,
                        'reopen_reason' => $approval, 'updated_by_user_id' => $actor, 'updated_at' => $now]);
                if ($updated !== 1) throw new LogicException('GP reversal compare-and-swap gagal; rollback.');
                $writes++;
                if (!empty($options['f15a_hf01_domain'])) {
                    app(FinanceF15AHf01PtDomainLifecycleService::class)
                        ->afterReverse(DB::table('finance_general_postings')->where('id', $gpId)->first(),
                            (string) $data['original_pt_journal_id'], $journalId);
                    $writes += 2;
                } elseif (!empty($options['f15a_hf02_domain'])) {
                    app(FinanceF15AHf02SalesSettlementLifecycleService::class)
                        ->afterReverse(DB::table('finance_general_postings')->where('id', $gpId)->first(),
                            (string) $data['original_pt_journal_id'], $journalId);
                    $writes += 2;
                } elseif (!empty($options['f15a_hf03_domain'])) {
                    app(FinanceF15AHf03PayrollPurchasingLifecycleService::class)
                        ->afterReverse(DB::table('finance_general_postings')->where('id',$gpId)->first(),
                            (string)$data['original_pt_journal_id'], $journalId);
                    $writes += 2;
                } elseif (!empty($options['f15a_hf04_domain'])) {
                    app(FinanceF15AHf04StockHppLifecycleService::class)
                        ->afterReverse(DB::table('finance_general_postings')->where('id',$gpId)->first(),
                            (string)$data['original_pt_journal_id'], $journalId);
                    $writes += 2;
                }
            }
            return ['contract' => 'ERP-FIX-FINANCE-F03-HF06-HF01',
                'mode' => $isLocal ? 'LOCAL_APPLY' : 'STAGING_APPLY',
                'status' => $action === 'post'
                    ? ($isLocal ? 'LOCAL_PT_JOURNAL_POSTED' : 'STAGING_PT_JOURNAL_POSTED')
                    : ($isLocal ? 'LOCAL_PT_JOURNAL_REVERSED' : 'STAGING_PT_JOURNAL_REVERSED'),
                'company_code' => $company, 'general_posting_id' => $gpId,
                'journal_entry_id' => $journalId, 'journal_no' => $journalNo,
                'posting_version' => (int) ($data['posting_version_to'] ?? 0),
                'plan_sha256' => $plan['plan_sha256'], 'line_count' => count($data['lines']),
                'database_writes' => $writes, 'production_writer_armed' => false,
                'legacy_journal_writes' => 0, 'active_gp_writer' => 'LEGACY_UNCHANGED'];
        }, 3);
    }

    private function frozenLines(object $gp): array
    {
        $meta = json_decode((string) $gp->metadata, true);
        if (!is_array($meta) || ($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT'
            || !str_starts_with((string) $gp->source_key, 'ERP11:')) {
            throw new LogicException('Staging writer hanya menerima GP V11_NATIVE_SNAPSHOT ERP11.');
        }
        $rows = DB::table(self::SNAPSHOTS)->where('general_posting_id', $gp->id)
            ->orderBy('line_no')->limit(101)->get();
        if ($rows->count() < 2 || $rows->count() > 100) throw new LogicException('Frozen line harus 2–100.');
        $lines = []; $debit = 0; $credit = 0;
        foreach ($rows as $index => $row) {
            $line = ['line_no' => $index + 1, 'company_code' => (string) $row->company_code,
                'company_coa_id' => (string) $row->company_coa_id,
                'account_code' => (string) $row->account_code, 'account_name' => (string) $row->account_name,
                'account_type' => (string) $row->account_type, 'normal_balance' => (string) $row->normal_balance,
                'debit' => (string) $row->debit, 'credit' => (string) $row->credit,
                'description' => (string) ($row->description ?? '')];
            if ((int) $row->line_no !== $index + 1 || (int) $row->posting_version !== 0
                || (string) $row->company_code !== (string) $gp->company_code
                || (string) $row->source_key !== (string) $gp->source_key
                || (string) $row->source_identity !== (string) ($meta['source_identity'] ?? '')
                || (string) $row->source_fingerprint !== (string) $gp->source_fingerprint
                || (string) $row->business_date !== (string) $gp->business_date
                || (string) $row->journal_date !== (string) $gp->journal_date
                || !hash_equals((string) $row->line_sha256, FinanceF03V11GpDraftSnapshotService::lineHash($line))) {
                throw new LogicException('Frozen line source/hash tidak cocok.');
            }
            $account = DB::table('finance_v11_company_coas')->where('company_code', $gp->company_code)
                ->where('id', $line['company_coa_id'])->first(['id','is_active','is_postable','is_header']);
            if (!$account || !$account->is_active || !$account->is_postable || $account->is_header
                || !in_array($line['normal_balance'], ['DEBIT','CREDIT'], true)) {
                throw new LogicException('Akun frozen tidak aktif/postable atau tidak sesuai PT.');
            }
            $d = PtJournalDraftPlanner::decimalToCents($line['debit']);
            $c = PtJournalDraftPlanner::decimalToCents($line['credit']);
            if (($d === 0 && $c === 0) || ($d > 0 && $c > 0)) throw new LogicException('Debit/kredit frozen tidak valid.');
            $debit += $d; $credit += $c; $lines[] = $line;
        }
        $sha = hash('sha256', json_encode(['company_code' => (string) $gp->company_code, 'lines' => $lines],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        foreach ($rows as $row) {
            if (!hash_equals((string) $row->snapshot_sha256, $sha)) throw new LogicException('Frozen snapshot SHA mismatch.');
        }
        $recovery = DB::table(FinanceF03Hf01LegacyDraftRecoveryService::EVIDENCE_TABLE)
            ->where('general_posting_id', $gp->id)->first();
        if ($recovery) {
            if (!empty($meta['f03_snapshot_sha256']) || (int) $recovery->line_count !== count($lines)
                || (string) $recovery->recovery_basis !== 'PRE_F03_METADATA_WITH_CURRENT_COA'
                || !hash_equals((string) $recovery->original_metadata_sha256,
                    hash('sha256', (string) $gp->metadata))
                || !hash_equals((string) $recovery->original_source_fingerprint, (string) $gp->source_fingerprint)
                || !hash_equals((string) $recovery->snapshot_sha256, $sha)) {
                throw new LogicException('Recovery evidence F03-HF01 tidak cocok.');
            }
        } elseif (!hash_equals((string) ($meta['f03_snapshot_sha256'] ?? ''), $sha)) {
            throw new LogicException('Original F03 snapshot tidak cocok.');
        }
        if ($debit <= 0 || $debit !== $credit
            || PtJournalDraftPlanner::centsToDecimal($debit) !== (string) $gp->amount) {
            throw new LogicException('Jumlah debit/kredit/GP amount tidak seimbang.');
        }
        return ['lines' => $lines, 'sha256' => $sha,
            'debit' => PtJournalDraftPlanner::centsToDecimal($debit),
            'credit' => PtJournalDraftPlanner::centsToDecimal($credit)];
    }

    private function periodStatus(string $company, string $businessDate, string $journalDate): array
    {
        self::assertDate($businessDate); self::assertDate($journalDate);
        $months = array_unique([substr($businessDate, 0, 7), substr($journalDate, 0, 7)]);
        sort($months);
        $records = [];
        foreach ($months as $month) {
            $row = DB::table(self::PERIODS)->where('company_code', $company)
                ->where('period_ym', $month)->first(['is_locked','approval_reference']);
            $records[] = ['month' => $month, 'exists' => $row !== null,
                'locked' => $row ? (bool) $row->is_locked : null,
                'approval_present' => $row && mb_strlen(trim((string) $row->approval_reference)) >= 10];
        }
        return ['periods' => $records, 'all_explicit_open_with_approval' =>
            !in_array(false, array_map(static fn ($row) => $row['exists']
                && $row['locked'] === false && $row['approval_present'], $records), true)];
    }

    private static function assertDate(string $date): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) throw new InvalidArgumentException('Tanggal YYYY-MM-DD wajib.');
        $p = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$p || $p->format('Y-m-d') !== $date) throw new InvalidArgumentException('Tanggal tidak valid.');
    }
}
