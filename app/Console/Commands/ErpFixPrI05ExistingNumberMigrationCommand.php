<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * I05 standalone backfill. A plan never writes SQL. APPLY is an explicit,
 * fingerprint-armed transaction that allocates from I04's existing counters.
 * No GL, approved snapshot, PDF, posted document or event is overwritten.
 */
final class ErpFixPrI05ExistingNumberMigrationCommand extends Command
{
    protected $signature = 'erp-fix-pr:i05-numbers
        {--type=ALL : PR, PO, or ALL}
        {--limit=300 : Maximum historical records to inspect per type (1..1000)}
        {--after= : Optional ULID cursor, run separately for PR/PO}
        {--review-file= : JSON with external-reference review approvals}
        {--apply= : Plan JSON basename, from storage/app/erp-fix-pr-i05}
        {--rollback= : Applied plan JSON basename, from storage/app/erp-fix-pr-i05}
        {--arm= : SHA-256 of the exact plan file}
        {--ack-rollback= : Must equal I_ACCEPT_EXTERNAL_ROLLBACK_RISK}
        {--lookup= : Find old PR/PO number in the retained I05 aliases}';

    protected $description = 'I05: audit/map and carefully renumber historical Purchasing V2 PR/PO; default is read-only SQL';

    private const KINDS = [
        'PURCHASE' => '01', 'ASSET' => '02', 'SERVICE' => '04',
        'TRANSPORT_ACCOMMODATION' => '05', 'RESEARCH_TRAINING' => '06',
    ];
    private const CHAMBERS = [
        'EXECUTIVE' => '1', 'FINANCE' => '2', 'OPERASIONAL' => '3',
        'HUMAN_RESOURCE' => '4', 'GENERAL_AFFAIR' => '5',
        'PURCHASING' => '6', 'BRAND' => '7', 'WAREHOUSE' => '8',
    ];
    private const FINANCIAL_TABLES = [
        'pur_v2_disbursements', 'pur_v2_finance_settlements',
        'pur_v2_realizations', 'pur_v2_goods_receipts',
        'pur_v2_ap_liabilities', 'pur_v2_i12_completions',
        'pur_v2_i12_posting_intents', 'pur_v2_reimbursement_payouts',
        'pur_v2_reimbursements',
        'pur_v2_settlement_legs', 'pur_v2_shortfalls',
        'pur_v2_surplus_returns', 'pur_v2_surplus_reference_claims',
        'pur_v2_i11_acceptance_drafts', 'pur_v2_i11_final_reviews',
    ];

    public function handle(): int
    {
        try {
            if (DB::connection()->getDriverName() !== 'mysql') {
                throw new DomainException('I05 memerlukan MySQL/InnoDB yang sama dengan I04.');
            }
            foreach (['pur_v2_requests', 'pur_v2_purchase_orders', 'pur_v2_document_sequences',
                'pur_v2_i05_number_migrations', 'pur_v2_approval_tasks',
                'pur_v2_realizations', 'pur_v2_disbursements',
                'pur_v2_finance_settlements', 'pur_v2_goods_receipts',
                'pur_v2_i12_posting_intents'] as $table) {
                if (!Schema::hasTable($table)) {
                    throw new DomainException('Tabel belum ada: ' . $table . '. Jalankan migration I04/I05 spesifik dahulu.');
                }
            }
            $lookup = trim((string) $this->option('lookup'));
            if ($lookup !== '') {
                return $this->lookup($lookup);
            }
            $apply = trim((string) $this->option('apply'));
            $rollback = trim((string) $this->option('rollback'));
            if ($apply !== '' && $rollback !== '') {
                throw new DomainException('Gunakan --apply atau --rollback; tidak boleh keduanya.');
            }
            if ($apply !== '' || $rollback !== '') {
                return $this->executePlan($apply !== '' ? $apply : $rollback, $rollback !== '');
            }
            if (trim((string) $this->option('arm')) !== '') {
                throw new DomainException('--arm hanya untuk --apply/--rollback.');
            }
            return $this->createPlan();
        } catch (Throwable $e) {
            $this->error('SAFE_STOP I05: ' . $e->getMessage());
            $this->warn('Tidak ada partial commit dari transaksi APPLY/ROLLBACK yang gagal.');
            return self::FAILURE;
        }
    }

    private function lookup(string $number): int
    {
        $rows = DB::table('pur_v2_i05_number_migrations')
            ->where('old_number', $number)->orWhere('new_number', $number)
            ->orderByDesc('applied_at')->get();
        if ($rows->isEmpty()) {
            $this->warn('Nomor tidak ditemukan pada alias I05 (bukan bukti dokumen tidak ada).');
            return self::SUCCESS;
        }
        foreach ($rows as $row) {
            $this->line(json_encode([
                'type' => $row->document_type, 'id' => $row->document_id,
                'old' => $row->old_number, 'new' => $row->new_number,
                'status' => $row->status, 'reviewer' => $row->reviewer,
            ], JSON_UNESCAPED_SLASHES));
        }
        return self::SUCCESS;
    }

    private function createPlan(): int
    {
        $type = strtoupper(trim((string) $this->option('type')));
        if (!in_array($type, ['PR', 'PO', 'ALL'], true)) {
            throw new DomainException('--type harus PR / PO / ALL.');
        }
        $limit = (int) $this->option('limit');
        if ($limit < 1 || $limit > 1000) {
            throw new DomainException('--limit hanya 1..1000 per jenis dokumen.');
        }
        $after = strtoupper(trim((string) $this->option('after')));
        if ($after !== '' && !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $after)) {
            throw new DomainException('--after bukan ULID yang valid.');
        }
        $review = $this->loadReviewFile(trim((string) $this->option('review-file')));
        $rows = [];
        $cursors = [];
        $types = $type === 'ALL' ? ['PR', 'PO'] : [$type];
        foreach ($types as $documentType) {
            $table = $this->documentTable($documentType);
            $column = $this->numberColumn($documentType);
            $prefix = $documentType === 'PR' ? '157' : '110';
            $query = DB::table($table)->whereNotNull($column)
                ->whereRaw($column . ' NOT REGEXP ?', ['^' . $prefix . '[0-9]{12}$']);
            if ($after !== '') {
                $query->where('id', '>', $after);
            }
            $selected = $query->orderBy('id')->limit($limit + 1)->get();
            $cursors[$documentType] = $selected->count() > $limit
                ? (string) $selected->get($limit - 1)->id : null;
            foreach ($selected->take($limit) as $item) {
                $rows[] = $this->inspect($documentType, $item, $review);
            }
        }

        // Chronological stable ordering *within* each global document/dated bucket.
        // Review-required records never allocate or consume a counter.
        usort($rows, static fn (array $a, array $b): int =>
            [$a['date_sort'], $a['type'], $a['id']] <=> [$b['date_sort'], $b['type'], $b['id']]);
        $counters = [];
        foreach ($rows as &$row) {
            if ($row['decision'] !== 'READY') {
                continue;
            }
            $key = $row['bucket'];
            if (!array_key_exists($key, $counters)) {
                $counters[$key] = (int) (DB::table('pur_v2_document_sequences')
                    ->where('document_prefix', substr($key, 0, 3))
                    ->where('business_date', substr($key, 3, 6))
                    ->where('kind_code', substr($key, 9, 2))
                    ->where('chamber_digit', substr($key, 11, 1))
                    ->value('last_counter') ?? 0);
            }
            $previous = $counters[$key];
            $new = $key . str_pad((string) ($previous + 1), 3, '0', STR_PAD_LEFT);
            if ($previous >= 999 || DB::table($this->documentTable($row['type']))
                ->where($this->numberColumn($row['type']), $new)->exists()) {
                $row['decision'] = 'REVIEW_REQUIRED';
                $row['reason'] = 'COUNTER_EXHAUSTED_OR_SEQUENCE_DRIFT';
                continue;
            }
            $row['before_counter'] = $previous;
            $row['new_number'] = $new;
            $counters[$key] = $previous + 1;
        }
        unset($row);

        $report = [
            'contract' => 'ERP-FIX-PR-I05', 'version' => 1,
            'mode' => 'DRY_RUN_NO_SQL_WRITE', 'generated_at' => now('Asia/Makassar')->toIso8601String(),
            'type' => $type, 'limit_per_type' => $limit, 'after' => $after,
            'review_file_sha256' => $review['sha'], 'reviewer' => $review['reviewer'],
            'next_cursor' => $cursors, 'records' => $rows,
        ];
        $name = 'i05-plan-' . now('Asia/Makassar')->format('Ymd-His') . '-' . Str::lower(Str::random(8)) . '.json';
        $path = $this->planPath($name);
        if (file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new DomainException('Gagal menulis file plan I05.');
        }
        $csvPath = substr($path, 0, -5) . '.csv';
        $csv = fopen($csvPath, 'xb');
        if ($csv === false) {
            throw new DomainException('Gagal menulis CSV mapping I05.');
        }
        try {
            fputcsv($csv, ['type', 'document_id', 'old_number', 'proposed_new_number',
                'decision', 'reason', 'status', 'manual_review', 'reviewer']);
            foreach ($rows as $row) {
                // Neutralize spreadsheet formulas if historical external IDs contain =/+/-/@.
                $cells = [$row['type'], $row['id'], $row['old_number'], $row['new_number'],
                    $row['decision'], $row['reason'], $row['status'], $row['manual_review'] ? 'YES' : 'NO',
                    $row['reviewer']];
                fputcsv($csv, array_map(static function ($value): string {
                    $text = (string) ($value ?? '');
                    return preg_match('/^[=+@\-\t\r]/', $text) ? "'" . $text : $text;
                }, $cells));
            }
        } finally {
            fclose($csv);
        }
        $digest = hash_file('sha256', $path);
        $counts = array_count_values(array_column($rows, 'decision'));
        $this->info('I05 DRY_RUN — tidak menulis database.');
        $this->line('Report: ' . $path);
        $this->line('Mapping CSV: ' . $csvPath);
        $this->line('SHA-256/--arm: ' . $digest);
        $this->line(json_encode(['counts' => $counts, 'next_cursor' => $cursors], JSON_UNESCAPED_SLASHES));
        if (($counts['REVIEW_REQUIRED'] ?? 0) > 0 || ($counts['FROZEN_FINANCIAL'] ?? 0) > 0) {
            $this->warn('Ada record yang tidak diubah. Buka report untuk alasan per-record; PO selalu memerlukan review eksplisit.');
        }
        return self::SUCCESS;
    }

    private function inspect(string $type, object $row, array $review): array
    {
        $old = (string) $row->{$this->numberColumn($type)};
        $id = (string) $row->id;
        $parent = $type === 'PO' ? DB::table('pur_v2_requests')->where('id', (string) $row->request_id)->first() : null;
        $mode = strtoupper((string) ($type === 'PR' ? $row->mode : ($parent->mode ?? '')));
        $category = strtoupper((string) $row->category_code);
        $chamber = strtoupper((string) $row->source_chamber);
        $date = $type === 'PR' ? $row->created_at : $row->issued_at;
        $approvedKey = $type . '/' . $id . '/' . $old;
        $manual = isset($review['approved'][$approvedKey]);
        $fingerprint = $this->fingerprint($type, $row, $parent, $old);
        $record = [
            'type' => $type, 'id' => $id, 'old_number' => $old,
            'new_number' => null, 'before_counter' => null,
            'date_sort' => (string) ($date ?? ''), 'bucket' => null,
            'status' => (string) $row->status, 'source_digest' => $fingerprint,
            'decision' => 'REVIEW_REQUIRED', 'reason' => '',
            'manual_review' => $manual, 'reviewer' => $manual ? $review['reviewer'] : null,
        ];
        if ($type === 'PO' && !$parent) {
            $record['reason'] = 'PARENT_REQUEST_MISSING';
            return $record;
        }
        if (DB::table('pur_v2_i05_number_migrations')
            ->where('document_type', $type)->where('document_id', $id)->exists()) {
            $record['reason'] = 'ALREADY_MIGRATED_OR_ROLLED_BACK';
            return $record;
        }
        if ($this->hasFinancialExecution($type === 'PR' ? $id : (string) $row->request_id,
            $type === 'PO' ? $id : null)) {
            $record['decision'] = 'FROZEN_FINANCIAL';
            $record['reason'] = 'EXECUTION_OR_GL_REFERENCE_EXISTS';
            return $record;
        }
        if ($type === 'PO' && $mode === 'REIMBURSE') {
            $record['reason'] = 'REIMBURSE_PO_NOT_SUPPORTED_BY_I04';
            return $record;
        }
        $kind = $mode === 'REIMBURSE' ? '07' : (self::KINDS[$category] ?? null);
        $digit = self::CHAMBERS[$chamber] ?? null;
        if ($date === null || trim((string)$date) === '' || !$kind || !$digit
            || !in_array($mode, ['PENGAJUAN', 'REIMBURSE'], true)
            || ($mode === 'REIMBURSE' && $category !== 'REIMBURSE' && !isset(self::KINDS[$category]))
            || ($type === 'PO' && $row->status !== 'ISSUED')) {
            $record['reason'] = 'INVALID_DATE_CATEGORY_CHAMBER_OR_STATUS';
            return $record;
        }
        try {
            $shortDate = CarbonImmutable::parse((string) $date, 'Asia/Makassar')->format('ymd');
        } catch (Throwable) {
            $record['reason'] = 'INVALID_HISTORIC_DATE';
            return $record;
        }
        $record['bucket'] = ($type === 'PR' ? '157' : '110') . $shortDate . $kind . $digit;
        $hasWorkflow = $type === 'PR' && (
            DB::table('pur_v2_purchase_orders')->where('request_id', $id)->exists()
            || (Schema::hasTable('pur_v2_approval_tasks')
                && DB::table('pur_v2_approval_tasks')->where('request_id', $id)->exists())
            || !empty($row->external_source_key) || !empty($row->legacy_fund_request_id)
        );
        $automatic = $type === 'PR' && $row->status === 'DRAFT' && !$hasWorkflow;
        if ($automatic || $manual) {
            $record['decision'] = 'READY';
            $record['reason'] = $automatic ? 'DRAFT_NO_WORKFLOW_OR_EXECUTION' : 'EXPLICIT_EXTERNAL_REVIEW';
        } else {
            $record['reason'] = $type === 'PO' ? 'ISSUED_PO_REQUIRES_MANUAL_EXTERNAL_REVIEW'
                : 'SUBMITTED_OR_WORKFLOW_REQUIRES_MANUAL_REVIEW';
        }
        return $record;
    }

    private function hasFinancialExecution(string $requestId, ?string $poId): bool
    {
        foreach (self::FINANCIAL_TABLES as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            if (Schema::hasColumn($table, 'request_id')
                && DB::table($table)->where('request_id', $requestId)->exists()) {
                return true;
            }
            if ($poId !== null && Schema::hasColumn($table, 'purchase_order_id')
                && DB::table($table)->where('purchase_order_id', $poId)->exists()) {
                return true;
            }
        }
        return false;
    }

    private function fingerprint(string $type, object $row, ?object $parent, string $number): string
    {
        $workflow = [];
        if ($type === 'PR') {
            // Freeze *related identifiers and statuses* too, not only the PR row.
            // A PO created after DRY_RUN changes this fingerprint, even when a
            // legacy raw SQL path forgets to update pur_v2_requests.updated_at.
            $workflow['po_statuses'] = DB::table('pur_v2_purchase_orders')
                ->where('request_id', (string) $row->id)->orderBy('id')
                ->pluck('status', 'id')->toArray();
            if (Schema::hasTable('pur_v2_approval_tasks')) {
                $workflow['approval_statuses'] = DB::table('pur_v2_approval_tasks')
                    ->where('request_id', (string) $row->id)->orderBy('id')
                    ->pluck('status', 'id')->toArray();
            }
        }
        return hash('sha256', json_encode([
            'type' => $type, 'id' => (string) $row->id, 'number' => $number,
            'request_id' => $type === 'PO' ? (string) $row->request_id : (string) $row->id,
            'status' => (string) $row->status,
            'mode' => (string) ($type === 'PR' ? $row->mode : ($parent->mode ?? '')),
            'parent_status' => (string) ($parent->status ?? ''),
            'category' => (string) $row->category_code,
            'chamber' => (string) $row->source_chamber,
            'company' => (string) $row->company_code,
            'date' => (string) ($type === 'PR' ? $row->created_at : $row->issued_at),
            'updated_at' => (string) $row->updated_at,
            'external_source_key' => (string) ($type === 'PR' ? $row->external_source_key : ''),
            'legacy_source' => (string) ($type === 'PR' ? $row->legacy_fund_request_id : ''),
            'workflow' => $workflow,
            // Detect snapshot mutation even if a legacy raw SQL path forgets updated_at.
            'payload_sha256' => hash('sha256', (string) ($type === 'PR' ? $row->context_snapshot
                : $row->review_snapshot . '|' . $row->item_snapshot)),
        ], JSON_THROW_ON_ERROR));
    }

    private function loadReviewFile(string $name): array
    {
        if ($name === '') {
            return ['sha' => null, 'reviewer' => null, 'approved' => []];
        }
        $path = $this->planPath($name);
        if (!is_file($path)) {
            throw new DomainException('File JSON review/plan tidak ditemukan: ' . $name);
        }
        $json = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (($json['acknowledgement'] ?? '') !== 'I_HAVE_CHECKED_EXTERNAL_GL_PDF_VENDOR_REFERENCES'
            || trim((string) ($json['reviewer'] ?? '')) === '') {
            throw new DomainException('Review manual wajib reviewer + acknowledgement persis sesuai template.');
        }
        $approved = [];
        foreach ($json['records'] ?? [] as $item) {
            $type = strtoupper((string) ($item['type'] ?? ''));
            $id = strtoupper((string) ($item['id'] ?? ''));
            $old = (string) ($item['old_number'] ?? '');
            if (!in_array($type, ['PR', 'PO'], true) || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id)
                || $old === '' || strlen($old) > 64) {
                throw new DomainException('Review manual berisi type/id/old_number tidak valid.');
            }
            $approved[$type . '/' . $id . '/' . $old] = true;
        }
        return ['sha' => hash_file('sha256', $path),
            'reviewer' => substr(trim((string) $json['reviewer']), 0, 120), 'approved' => $approved];
    }

    private function executePlan(string $name, bool $rollback): int
    {
        $path = $this->planPath($name);
        if (!is_file($path)) {
            throw new DomainException('Plan JSON tidak ditemukan: ' . $name);
        }
        $digest = hash_file('sha256', $path);
        $arm = strtolower(trim((string) $this->option('arm')));
        if (!preg_match('/^[0-9a-f]{64}$/', $arm) || !hash_equals($digest, $arm)) {
            throw new DomainException('SHA-256 --arm tidak sama dengan file plan; rencana tidak boleh diubah.');
        }
        $plan = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (($plan['contract'] ?? '') !== 'ERP-FIX-PR-I05' || ($plan['version'] ?? 0) !== 1
            || ($plan['mode'] ?? '') !== 'DRY_RUN_NO_SQL_WRITE' || !is_array($plan['records'] ?? null)) {
            throw new DomainException('Kontrak plan tidak valid.');
        }
        if ($rollback && (string) $this->option('ack-rollback') !== 'I_ACCEPT_EXTERNAL_ROLLBACK_RISK') {
            throw new DomainException('Rollback memerlukan --ack-rollback=I_ACCEPT_EXTERNAL_ROLLBACK_RISK.');
        }
        $ready = array_values(array_filter($plan['records'], static fn (array $r): bool =>
            ($r['decision'] ?? '') === 'READY'));
        if (!$ready) {
            $this->warn('Tidak ada record READY; tidak ada database yang diubah.');
            return self::SUCCESS;
        }
        // No cross-record partial writes: either every row and every counter/alias commits,
        // or MySQL rolls the whole batch back. Run during a maintenance window.
        $outcome = DB::transaction(function () use ($ready, $digest, $rollback): string {
            $ledgerCount = 0;
            foreach ($ready as $record) {
                $existing = DB::table('pur_v2_i05_number_migrations')
                    ->where('document_type', $record['type'])
                    ->where('document_id', $record['id'])->lockForUpdate()->first();
                if ($existing) {
                    if ($existing->plan_sha256 !== $digest || $existing->new_number !== $record['new_number']
                        || $existing->old_number !== $record['old_number']) {
                        throw new DomainException('Record memiliki alias dari plan lain: ' . $record['id']);
                    }
                    $ledgerCount++;
                }
            }
            if (!$rollback && $ledgerCount === count($ready)) {
                foreach ($ready as $record) {
                    $ledger = DB::table('pur_v2_i05_number_migrations')
                        ->where('document_type', $record['type'])->where('document_id', $record['id'])->first();
                    if ($ledger->status !== 'APPLIED') {
                        throw new DomainException('Plan pernah di-rollback dan tidak boleh apply ulang.');
                    }
                    $current = DB::table($this->documentTable($record['type']))->where('id', $record['id'])
                        ->lockForUpdate()->first();
                    if (!$current || (string) $current->{$this->numberColumn($record['type'])} !== $record['new_number']) {
                        throw new DomainException('Idempotency mismatch: ' . $record['id']);
                    }
                }
                return 'ALREADY_APPLIED';
            }
            if (!$rollback && $ledgerCount !== 0) {
                throw new DomainException('Partial ledger dari plan ditemukan; SAFE_STOP.');
            }
            if ($rollback && $ledgerCount !== count($ready)) {
                throw new DomainException('Rollback hanya untuk plan yang sudah diterapkan seluruhnya.');
            }
            // Lock affected documents before evaluating eligibility and performing writes.
            foreach ($ready as $record) {
                $type = $record['type'];
                $table = $this->documentTable($type);
                $column = $this->numberColumn($type);
                $current = DB::table($table)->where('id', $record['id'])->lockForUpdate()->first();
                if (!$current) {
                    throw new DomainException('Dokumen hilang: ' . $record['id']);
                }
                $old = $record['old_number'];
                $expected = $rollback ? $record['new_number'] : $old;
                if ((string) $current->{$column} !== $expected) {
                    throw new DomainException('Nomor source berubah: ' . $record['id']);
                }
                $parent = $type === 'PO' ? DB::table('pur_v2_requests')
                    ->where('id', (string) $current->request_id)->first() : null;
                $sourceDigest = $this->fingerprint($type, $current, $parent, $old);
                if (!hash_equals((string) $record['source_digest'], $sourceDigest)) {
                    throw new DomainException('Source berubah setelah plan: ' . $record['id']);
                }
                $risk = $this->inspect($type, $this->withOldNumber($current, $column, $old), [
                    'approved' => $record['manual_review'] ? [$type . '/' . $record['id'] . '/' . $old => true] : [],
                    'reviewer' => $record['reviewer'], 'sha' => null,
                ]);
                // inspect() sees the ledger on rollback. For rollback we enforce
                // the stricter financial/state checks directly instead.
                if ($rollback) {
                    if ($this->hasFinancialExecution($type === 'PR' ? $record['id'] : (string) $current->request_id,
                        $type === 'PO' ? $record['id'] : null)) {
                        throw new DomainException('Sudah ada eksekusi/GL setelah migrasi: ' . $record['id']);
                    }
                    $ledger = DB::table('pur_v2_i05_number_migrations')
                        ->where('document_type', $type)->where('document_id', $record['id'])->first();
                    if ($ledger->status !== 'APPLIED') {
                        throw new DomainException('Alias tidak berstatus APPLIED: ' . $record['id']);
                    }
                } elseif ($risk['decision'] !== 'READY' || $risk['bucket'] !== $record['bucket']) {
                    throw new DomainException('Eligibility berubah: ' . $record['id'] . ' ' . $risk['reason']);
                }
                if (!$rollback) {
                    $bucket = (string) $record['bucket'];
                    DB::statement('INSERT INTO pur_v2_document_sequences
                        (document_prefix, business_date, kind_code, chamber_digit, last_counter, created_at, updated_at)
                        VALUES (?, ?, ?, ?, 1, NOW(), NOW())
                        ON DUPLICATE KEY UPDATE last_counter = last_counter + 1, updated_at = NOW()', [
                        substr($bucket, 0, 3), substr($bucket, 3, 6), substr($bucket, 9, 2), substr($bucket, 11, 1),
                    ]);
                    $counter = (int) DB::table('pur_v2_document_sequences')
                        ->where('document_prefix', substr($bucket, 0, 3))
                        ->where('business_date', substr($bucket, 3, 6))
                        ->where('kind_code', substr($bucket, 9, 2))
                        ->where('chamber_digit', substr($bucket, 11, 1))
                        ->lockForUpdate()->value('last_counter');
                    if ($counter !== (int) $record['before_counter'] + 1 || $counter > 999
                        || $bucket . str_pad((string) $counter, 3, '0', STR_PAD_LEFT) !== $record['new_number']) {
                        throw new DomainException('Counter I04 berubah; buat plan ulang, tidak ada nomor terpakai.');
                    }
                }
                $update = [$column => $rollback ? $old : $record['new_number'],
                    'updated_at' => $current->updated_at];
                if ($type === 'PO') {
                    // issued_at has ON UPDATE CURRENT_TIMESTAMP in the historical schema.
                    // Explicitly preserve the original issue date during renumbering.
                    $update['issued_at'] = $current->issued_at;
                }
                if (DB::table($table)->where('id', $record['id'])->where($column, $expected)
                    ->update($update) !== 1) {
                    throw new DomainException('Conditional write gagal: ' . $record['id']);
                }
                if ($rollback) {
                    DB::table('pur_v2_i05_number_migrations')
                        ->where('document_type', $type)->where('document_id', $record['id'])
                        ->update(['status' => 'ROLLED_BACK', 'rolled_back_at' => now(), 'updated_at' => now()]);
                } else {
                    DB::table('pur_v2_i05_number_migrations')->insert([
                        'id' => (string) Str::ulid(), 'document_type' => $type,
                        'document_id' => $record['id'], 'old_number' => $old,
                        'new_number' => $record['new_number'],
                        'source_digest' => $record['source_digest'], 'plan_sha256' => $digest,
                        'reviewer' => $record['reviewer'], 'status' => 'APPLIED',
                        'applied_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            return $rollback ? 'ROLLED_BACK' : 'APPLIED';
        }, 1);
        $this->info('I05 ' . $outcome . ' — ' . count($ready) . ' record READY dalam satu transaksi.');
        $this->warn('Nomor I04 yang sudah dialokasikan TIDAK di-reuse, termasuk setelah rollback.');
        return self::SUCCESS;
    }

    private function withOldNumber(object $row, string $column, string $old): object
    {
        $copy = clone $row;
        $copy->{$column} = $old;
        return $copy;
    }

    private function documentTable(string $type): string
    {
        if (!in_array($type, ['PR', 'PO'], true)) {
            throw new DomainException('Tipe dokumen tidak valid.');
        }
        return $type === 'PR' ? 'pur_v2_requests' : 'pur_v2_purchase_orders';
    }

    private function numberColumn(string $type): string
    {
        return $type === 'PR' ? 'request_number' : 'order_number';
    }

    private function planPath(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,140}\.json$/', $name)
            || str_contains($name, '..')) {
            throw new DomainException('Nama file JSON harus basename sederhana, tanpa path.');
        }
        $directory = storage_path('app/erp-fix-pr-i05');
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new DomainException('Tidak dapat membuat direktori laporan I05.');
        }
        return $directory . DIRECTORY_SEPARATOR . $name;
    }
}
