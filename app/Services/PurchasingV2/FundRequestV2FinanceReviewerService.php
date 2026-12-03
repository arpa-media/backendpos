<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2ApprovalTask;
use App\Models\PurchasingV2\FundRequestV2Event;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * I07 Finance Reviewer: a dedicated, transactional bridge for FINANCE_REVIEW only.
 * No authority to issue PO, release money, create AP, or post the GL.
 */
final class FundRequestV2FinanceReviewerService
{
    public function __construct(
        private readonly FundRequestV2MatrixAccessService $access,
        private readonly FundRequestV2V6I05HandoffService $handoff,
    ) {}

    public function queue(User $actor, ?string $company = null, ?string $chamber = null): array
    {
        $this->enabled();
        $company = strtoupper(trim((string) $company));
        $chamber = strtoupper(trim((string) $chamber));
        if ($company !== '' && !in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
            throw new DomainException('PT/Company tidak valid.');
        }
        if ($chamber !== '' && !isset(\App\Support\PurchasingV2\FundRequestV2PermissionCatalog::CHAMBERS[$chamber])) {
            throw new DomainException('Chamber tidak valid.');
        }
        // I05: a READ queue needs View, not Process. Read access still passes
        // exact FINANCE/REVIEWER + PT scope + Matrix AND Spatie per document.
        // POST decisions remain strictly Process-gated in authorize().
        if (!$actor->can('purchasing_v2.approval.finance_reviewer.view')) {
            return ['items' => [], 'has_more' => false];
        }
        $identity = app(FundRequestV2V7I03DataScopeService::class)->identity($actor);
        if (!$identity['active'] || $identity['role'] !== 'FINANCE' || $identity['level'] !== 'REVIEWER') {
            return ['items' => [], 'has_more' => false];
        }
        // Include FINANCE_REVIEW documents lacking a valid task/proof as
        // visible-but-BLOCKED for an authorised reviewer. Never auto-repair
        // tasks, events or status, and never offer a decision on such rows.
        $query = FundRequestV2::query()->where('mode', 'PENGAJUAN')->where('status', 'FINANCE_REVIEW');
        // I05: eager-load the actual PRv2 audit/task chain in two additional
        // queries for the bounded queue, never an N+1 query per document.
        $query->with([
            'approvalTasks' => fn ($q) => $q->select('id', 'request_id', 'step_code', 'round_no',
                'status', 'decision', 'decided_at', 'decided_by_user_id', 'assigned_role', 'assigned_access_level',
                'assigned_user_id', 'metadata'),
            'events' => fn ($q) => $q->select('id', 'request_id', 'sequence_no',
                'action_code', 'from_status', 'to_status', 'actor_user_id', 'metadata'),
        ]);
        if ($company !== '') $query->where('company_code', $company);
        if ($chamber !== '') $query->where('source_chamber', $chamber);
        $limit = max(50, min(500, (int) config('purchasing_v2_i07.queue_scan_limit', 500)));
        $rows = $query->orderBy('status_changed_at')->orderBy('id')->limit($limit + 1)->get();
        $items = [];
        $visibilityMemo = [];
        foreach ($rows->take($limit) as $doc) {
            if (!$this->access->canReadFinanceReviewerInBatch($doc, $actor, $visibilityMemo)) continue;
            $handoff = $this->handoff->inspect($doc, (string) $actor->getKey());
            if ($handoff['ready']) {
                $handoff = app(FundRequestV2V7I07FinanceProofService::class)
                    ->inspect($doc, 'FINANCE_REVIEW', (string) $actor->getKey());
            }
            $allowed = $handoff['ready'] && $this->mayProcess($actor, $doc);
            $items[] = [
                ...$this->summary($doc),
                'can_decide' => $allowed,
                'review_state' => !$handoff['ready'] ? 'HANDOFF_BLOCKED'
                    : ($allowed ? 'READY' : 'VIEW_ONLY'),
                'handoff' => $handoff,
            ];
        }
        return ['items' => $items, 'has_more' => $rows->count() > $limit];
    }

    public function show(User $actor, string $id): array
    {
        $this->enabled();
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->viewPermission($actor, $doc);
        // Historic decisions remain readable; only live FINANCE_REVIEW needs
        // an active-cycle handoff before showing action buttons or accounts.
        $handoff = $doc->status === 'FINANCE_REVIEW'
            ? $this->handoff->inspect($doc, (string) $actor->getKey())
            : ['ready' => false, 'path' => '', 'reason' => 'Dokumen tidak lagi pada Finance Review.'];
        if ($handoff['ready']) {
            $handoff = app(FundRequestV2V7I07FinanceProofService::class)->inspect($doc,'FINANCE_REVIEW',(string)$actor->getKey());
        }
        $doc->load(['items' => fn ($q) => $q->orderBy('line_no'), 'events' => fn ($q) => $q->orderBy('sequence_no')]);
        $documents = DB::table('pur_v2_request_attachments')->where('request_id', $id)
            ->get(['id', 'document_type', 'original_name', 'mime_type', 'size_bytes']);
        $canProcess = $handoff['ready'] && $this->mayProcess($actor, $doc);
        $pending = $handoff['ready']
            ? $doc->approvalTasks()->where('step_code', 'FINANCE_REVIEW')->where('status', 'PENDING')
                ->orderByDesc('created_at')->first(['id', 'round_no', 'status'])
            : null;
        $lastReview = DB::table('pur_v2_finance_reviews')->where('request_id', $id)
            ->orderByDesc('decided_at')->first(['decision', 'needed_on', 'estimated_payment_on',
                'funding_treasury_account_id', 'funding_account_snapshot', 'reviewer_note', 'decided_at']);
        // ERP_RA_V1_I07_FUNDS_PROJECTION: reuse the same I11 catalog as PO BankGate.
        $fundingCatalog = $canProcess && $pending !== null
            ? app(FundRequestV2I11BankCoaCatalogService::class)->forCompany((string) $doc->company_code)
            : ['company_code' => (string) $doc->company_code, 'status' => 'READ_ONLY',
                'items' => [], 'active_bank_coa_count' => 0, 'linked_bank_coa_count' => 0];
        $fundingState = $canProcess && $pending !== null
            ? app(ErpRaV1I07FundingEligibilityService::class)->forCompany((string) $doc->company_code, $fundingCatalog)
            : ['accounts' => [], 'summary' => ['status' => 'READ_ONLY', 'eligible_count' => null,
                'blocked_count' => null, 'partial' => false, 'database_writes' => 0]];
        return [
            ...$this->summary($doc),
            'request_note' => (string) (($doc->context_snapshot ?? [])['request_note'] ?? ''),
            'ga_ticket_reference' => (string) (($doc->context_snapshot ?? [])['ga_ticket_reference'] ?? ''),
            'needed_on' => (string) (($doc->context_snapshot ?? [])['needed_on'] ?? ''),
            'pending_task' => $pending?->toArray(),
            'handoff' => $handoff,
            'can_decide' => $canProcess && $pending !== null,
            'decision_hint' => !$handoff['ready'] ? $handoff['reason']
                : (!$canProcess ? 'View tersedia, tetapi Process Finance Reviewer belum diizinkan oleh Matrix/Spatie atau scope akun.' : null),
            'items' => $doc->items->map(fn ($line) => [
                'item_name' => (string) $line->item_name, 'qty' => (string) $line->qty,
                'uom' => (string) $line->uom, 'estimated_unit_price' => $line->estimated_unit_price === null ? null : (string) $line->estimated_unit_price,
                'estimated_total' => $line->estimated_total === null ? null : (string) $line->estimated_total,
                'notes' => (string) ($line->notes ?? ''),
            ])->all(),
            'documents' => $documents->map(fn ($f) => [
                'id' => (string) $f->id, 'document_type' => (string) $f->document_type,
                'original_name' => (string) $f->original_name, 'mime_type' => (string) $f->mime_type,
                'size_bytes' => (int) $f->size_bytes,
            ])->all(),
            'timeline' => $doc->events->map(fn ($e) => [
                'action' => (string) $e->action_code, 'from_status' => (string) $e->from_status,
                'status' => (string) $e->to_status, 'actor' => (array) ($e->actor_snapshot ?? []),
                'reason' => (string) ($e->reason ?? ''), 'at' => $e->occurred_at?->toIso8601String(),
            ])->all(),
            'last_review' => $lastReview ? [
                'decision' => (string) $lastReview->decision, 'needed_on' => $lastReview->needed_on,
                'estimated_payment_on' => $lastReview->estimated_payment_on,
                'funding_treasury_account_id' => $lastReview->funding_treasury_account_id,
                'funding_account_snapshot' => $lastReview->funding_account_snapshot
                    ? json_decode((string) $lastReview->funding_account_snapshot, true) : null,
                'reviewer_note' => (string) ($lastReview->reviewer_note ?? ''),
            ] : null,
            'funding_accounts' => $fundingState['accounts'],
            'funding_eligibility_summary' => $fundingState['summary'],
            // ERP-FIX-PR-I11: separate read-only COA inventory; never treated as a Treasury ID.
            'bank_coa_catalog' => $fundingCatalog,
            'funding_accounts_hint' => Schema::hasTable('finance_treasury_accounts')
                ? null : 'Master rekening Finance belum tersedia. Hubungi administrator untuk memeriksa konfigurasi rekening Finance.',
        ];
    }

    public function decide(User $actor, string $id, array $input): array
    {
        $this->enabled();
        $decision = strtoupper(trim((string) ($input['decision'] ?? '')));
        if (!in_array($decision, ['APPROVE', 'REJECT'], true)) throw new DomainException('Keputusan tidak valid.');
        $reason = trim((string) ($input['reason'] ?? ''));
        if (mb_strlen($reason) > 2000 || ($decision === 'REJECT' && mb_strlen($reason) < 5)) {
            throw new DomainException('Alasan penolakan wajib minimal 5 karakter dan maksimal 2000.');
        }
        $version = (int) ($input['expected_version'] ?? -1);
        $key = (string) ($input['idempotency_key'] ?? '');
        self::assertRequestInput($id, $version, $key);
        // I03: reviewer cannot supply or override requester-selected needed_on.
        $estimatedOn = $decision === 'APPROVE' ? self::date((string) ($input['estimated_payment_on'] ?? '')) : null;
        $accountId = $decision === 'APPROVE' ? strtoupper(trim((string) ($input['funding_treasury_account_id'] ?? ''))) : '';
        if ($decision === 'APPROVE' && ($estimatedOn === null || !self::ulid($accountId))) {
            throw new DomainException('Estimasi pembayaran dan rekening sumber dana wajib valid.');
        }
        $action = $decision === 'APPROVE' ? 'REVIEWER_APPROVE' : 'REVIEWER_REJECT';

        return DB::transaction(function () use ($actor, $id, $decision, $reason, $version, $key, $accountId,
            $estimatedOn, $action): array {
            $doc = FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->viewPermission($actor, $doc);
            $neededOn = $decision === 'APPROVE'
                ? self::date((string) (((array) ($doc->context_snapshot ?? []))['needed_on'] ?? '')) : null;
            if ($decision === 'APPROVE' && $neededOn === null) {
                throw new DomainException('Tanggal kebutuhan requester tidak tersedia. Tidak dapat disetujui; perlu revisi data pengajuan.');
            }
            $fingerprint = self::fingerprint([$id, $action, (string) $actor->getKey(), $reason, $neededOn, $estimatedOn, $accountId]);
            $old = FundRequestV2Event::query()->where('request_id', $id)->where('idempotency_key', $key)->first();
            if ($old) {
                if (!hash_equals((string) $old->operation_fingerprint, $fingerprint)
                    || (string) $old->actor_user_id !== (string) $actor->getKey()) {
                    throw new DomainException('Idempotency key digunakan untuk payload berbeda.');
                }
                return ['replayed' => true, 'event_id' => (string) $old->getKey(), 'request' => $this->summary($doc)];
            }
            if ((int) $doc->lock_version !== $version) throw new DomainException('Versi request berubah. Muat ulang halaman.');
            if ($doc->mode !== 'PENGAJUAN' || $doc->status !== 'FINANCE_REVIEW') {
                throw new DomainException('Request tidak sedang berada pada Finance Review.');
            }
            // Re-check under the locked root row; do not accept old GA/Executive
            // events from a previous revision, or a forged FINANCE_REVIEW status.
            $this->handoff->assertReady($doc, (string) $actor->getKey(), true);
            app(FundRequestV2V7I07FinanceProofService::class)->assertReady($doc,'FINANCE_REVIEW',(string)$actor->getKey(),true);
            $tasks = FundRequestV2ApprovalTask::query()->where('request_id', $id)
                ->where('step_code', 'FINANCE_REVIEW')->where('status', 'PENDING')->lockForUpdate()->get();
            if ($tasks->count() !== 1) throw new DomainException('Task Finance Review sudah diproses atau ambigu.');
            $task = $tasks->first();
            if ((string) $task->assigned_role !== 'FINANCE' || (string) $task->assigned_access_level !== 'REVIEWER'
                || ($task->assigned_user_id !== null && (string) $task->assigned_user_id !== (string) $actor->getKey())) {
                throw new AuthorizationException('Penugasan reviewer tidak sesuai.');
            }
            $account = $decision === 'APPROVE' ? $this->verifiedAccount($doc, $accountId) : null;
            $next = Machine::next((string) $doc->status, $action, (string) $doc->category_code, (string) $doc->mode);
            $reviewRound = (int) DB::table('pur_v2_finance_reviews')->where('request_id', $id)->max('round_no') + 1;
            $reviewId = (string) Str::ulid();
            $task->forceFill([
                'status' => $decision === 'APPROVE' ? 'APPROVED' : 'REJECTED',
                'decision' => $decision, 'decision_reason' => $reason !== '' ? $reason : null,
                'decided_by_user_id' => (string) $actor->getKey(),
                'actor_snapshot' => $this->actorSnapshot($actor), 'decided_at' => now(),
            ])->save();
            $event = $this->transitionEvent($doc, $actor, $action, $next, $key, $fingerprint, $reason, [
                'review_id' => $reviewId, 'approval_task_id' => (string) $task->getKey(),
                'needed_on' => $neededOn, 'estimated_payment_on' => $estimatedOn,
                'funding_treasury_account_id' => $account?->id,
            ]);
            DB::table('pur_v2_finance_reviews')->insert([
                'id' => $reviewId, 'request_id' => $id, 'round_no' => $reviewRound,
                'decision' => $decision, 'needed_on' => $neededOn, 'estimated_payment_on' => $estimatedOn,
                'funding_treasury_account_id' => $account?->id,
                'funding_account_snapshot' => $account ? json_encode($this->accountSnapshot($account), JSON_THROW_ON_ERROR) : null,
                'reviewer_note' => $reason !== '' ? $reason : null,
                'reviewer_user_id' => (string) $actor->getKey(),
                'approval_task_id' => (string) $task->getKey(), 'decision_event_id' => (string) $event->getKey(),
                'decided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($decision === 'APPROVE') {
                $nextRound = (int) FundRequestV2ApprovalTask::query()->where('request_id', $id)
                    ->where('step_code', 'FINANCE_APPROVAL')->max('round_no') + 1;
                $nextTask = new FundRequestV2ApprovalTask();
                $nextTask->forceFill([
                    'request_id' => $id, 'step_code' => 'FINANCE_APPROVAL', 'round_no' => $nextRound,
                    'status' => 'PENDING', 'assigned_role' => 'EXECUTIVE', 'assigned_access_level' => 'APPROVER', // ERP-PD-FIX-V1-I20-HF01
                    'metadata' => ['review_id' => $reviewId, 'review_event_id' => (string) $event->getKey(),
                        'company_code' => (string) $doc->company_code, 'source_chamber' => (string) $doc->source_chamber],
                ])->save();
            }
            return ['replayed' => false, 'event_id' => (string) $event->getKey(), 'request' => $this->summary($doc)];
        }, 3);
    }

    public function reopen(User $actor, string $id, int $version, string $key): array
    {
        if (config('purchasing_v2_i07.reviewer_reopen_enabled') !== true) {
            throw new AuthorizationException('Revisi Finance Reviewer belum aktif.');
        }
        self::assertRequestInput($id, $version, $key);
        $fingerprint = self::fingerprint([$id, 'REVISE_REQUEST', (string) $actor->getKey(), 'I07_REVIEWER_REJECT']);
        return DB::transaction(function () use ($actor, $id, $version, $key, $fingerprint): array {
            $doc = FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->access->assertCanView($doc, $actor);
            $this->access->authorize($doc, 'REVISE_REQUEST', (string) $actor->getKey());
            $old = FundRequestV2Event::query()->where('request_id', $id)->where('idempotency_key', $key)->first();
            if ($old) {
                if (!hash_equals((string) $old->operation_fingerprint, $fingerprint)
                    || (string) $old->actor_user_id !== (string) $actor->getKey()) {
                    throw new DomainException('Idempotency key sudah digunakan untuk aksi berbeda.');
                }
                return ['replayed' => true, 'request' => $this->summary($doc)];
            }
            if ((int) $doc->lock_version !== $version) throw new DomainException('Versi request berubah. Muat ulang.');
            if ($doc->status !== 'REJECTED_BY_REVIEWER' || $doc->mode !== 'PENGAJUAN') {
                throw new DomainException('Hanya pengajuan yang ditolak Finance Reviewer dapat direvisi.');
            }
            $latest = FundRequestV2Event::query()->where('request_id', $id)->orderByDesc('sequence_no')->first();
            if ($latest?->action_code !== 'REVIEWER_REJECT') throw new DomainException('Audit penolakan reviewer tidak cocok.');
            $next = Machine::next((string) $doc->status, 'REVISE_REQUEST', (string) $doc->category_code, (string) $doc->mode);
            $this->transitionEvent($doc, $actor, 'REVISE_REQUEST', $next, $key, $fingerprint, '', [
                'reopened_after' => 'REVIEWER_REJECT', 'resubmit_requires_executive' => true,
            ]);
            return ['replayed' => false, 'request' => $this->summary($doc)];
        }, 3);
    }

    public function privateAttachment(User $actor, string $id, string $attachmentId): object
    {
        $this->enabled();
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->viewPermission($actor, $doc);
        $file = DB::table('pur_v2_request_attachments')->where('request_id', $id)->where('id', $attachmentId)->first();
        if (!$file || $file->storage_disk !== 'local'
            || !str_starts_with((string) $file->storage_path, 'purchasing_v2/' . $id . '/')
            || !Storage::disk('local')->exists($file->storage_path)) {
            throw new DomainException('Dokumen tidak tersedia.');
        }
        return $file;
    }

    public function pr(User $actor, string $id): FundRequestV2
    {
        $this->enabled();
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->viewPermission($actor, $doc);
        if ($doc->status === 'DRAFT') throw new DomainException('PR belum diajukan.');
        return $doc->load(['items' => fn ($q) => $q->orderBy('line_no')]);
    }

    public static function assertRequestInput(string $id, int $version, string $key): void
    {
        if (!self::ulid($id) || $version < 0 || preg_match('/^[a-zA-Z0-9:_.-]{8,100}$/D', $key) !== 1) {
            throw new DomainException('ID request, versi, atau idempotency key tidak valid.');
        }
    }

    public static function date(string $value): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) return null;
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $parsed && $parsed->format('Y-m-d') === $value && (int) $parsed->format('Y') >= 2000
            && (int) $parsed->format('Y') <= 2100 ? $value : null;
    }

    private static function ulid(string $id): bool
    {
        return preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $id) === 1;
    }

    private static function fingerprint(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function enabled(): void
    {
        if (config('purchasing_v2_i07.finance_review_enabled') !== true) {
            throw new AuthorizationException('Finance Review sedang dinonaktifkan.');
        }
    }

    private function viewPermission(User $actor, FundRequestV2 $doc): void
    {
        $this->access->assertCanViewFinanceReviewerDocument($doc, $actor);
    }

    private function mayProcess(User $actor, FundRequestV2 $doc): bool
    {
        if (!$actor->can('purchasing_v2.approval.finance_reviewer.process')) return false;
        try {
            $this->access->authorize($doc, 'REVIEWER_APPROVE', (string) $actor->getKey());
            return true;
        }
        catch (AuthorizationException | DomainException) { return false; }
    }

    private function verifiedAccount(FundRequestV2 $doc, string $accountId): object
    {
        if (!Schema::hasTable('finance_treasury_accounts') || !Schema::hasTable('finance_chart_of_accounts')) {
            throw new DomainException('Master rekening Finance belum tersedia.');
        }
        $account = DB::table('finance_treasury_accounts as ta')
            ->join('finance_chart_of_accounts as coa', 'coa.id', '=', 'ta.finance_coa_id')
            ->where('ta.id', $accountId)->where('ta.company_code', (string) $doc->company_code)
            ->where('ta.is_active', true)->where('ta.account_type', 'BANK')
            ->where('coa.is_active', true)->where('coa.is_postable', true)->where('coa.is_header', false)
            ->lockForUpdate()->first(['ta.id', 'ta.company_code', 'ta.code', 'ta.name', 'ta.bank_name', 'ta.account_name',
                'ta.account_number', 'ta.account_type', 'ta.finance_coa_id', 'coa.code as coa_code']);
        if (!$account) throw new DomainException('Rekening tidak aktif, bukan BANK, atau bukan milik PT pengajuan.');
        // ERP_RA_V1_I07_FINAL_GATE: never approve a legacy-only BANK.
        // This runs INSIDE the existing locked PR decision transaction.
        $company = (string) $doc->company_code;
        if (in_array($company, ['BKJB', 'MDMF'], true)) {
            $gate = app(FundRequestV2I12BankGateService::class)->inspect($company, $accountId);
            if (!$gate['ready']) throw new DomainException('Finance Review ditahan: ' . (string) $gate['reason']);
            $catalog = app(FundRequestV2I11BankCoaCatalogService::class)->forCompany($company);
            $state = app(ErpRaV1I07FundingEligibilityService::class)->forCompany($company, $catalog);
            $eligible = collect($state['accounts'])->first(static fn (array $row): bool =>
                (string) $row['id'] === $accountId && $row['funding_eligible'] === true
                && $row['funding_mapping_status'] === 'VERIFIED_BRIDGE');
            if (!$eligible) throw new DomainException('Rekening sumber dana belum VERIFIED atau audit Treasury parsial. Review ulang mapping Finance.');
            $account->canonical_bank_coa_id = (string) $eligible['canonical_bank_coa_id'];
            $account->canonical_bank_coa_code = (string) $eligible['canonical_bank_coa_code'];
        }
        return $account;
    }

    private function accounts(FundRequestV2 $doc): array
    {
        if (!Schema::hasTable('finance_treasury_accounts') || !Schema::hasTable('finance_chart_of_accounts')) return [];
        return DB::table('finance_treasury_accounts as ta')
            ->join('finance_chart_of_accounts as coa', 'coa.id', '=', 'ta.finance_coa_id')
            ->where('ta.company_code', (string) $doc->company_code)
            ->where('ta.is_active', true)->where('ta.account_type', 'BANK')
            ->where('coa.is_active', true)->where('coa.is_postable', true)->where('coa.is_header', false)
            ->orderBy('ta.code')->limit(300)
            ->get(['ta.id', 'ta.company_code', 'ta.code', 'ta.name', 'ta.bank_name', 'ta.account_number', 'coa.code as finance_coa_code'])
            ->map(fn ($a) => [
                // ERP-PD-FIX-V1-I19: expose authoritative PT + COA for each Treasury BANK option.
                'company_code' => (string) $a->company_code, 'finance_coa_code' => (string) $a->finance_coa_code,
                'id' => (string) $a->id, 'code' => (string) $a->code,
                'name' => (string) $a->name, 'bank_name' => (string) ($a->bank_name ?? ''),
                'account_masked' => $a->account_number ? '••••' . substr((string) $a->account_number, -4) : '',
            ])->all();
    }

    private function accountSnapshot(object $account): array
    {
        return [
            'id' => (string) $account->id, 'company_code' => (string) $account->company_code,
            'code' => (string) $account->code, 'name' => (string) $account->name,
            'bank_name' => (string) ($account->bank_name ?? ''),
            'account_name' => (string) ($account->account_name ?? ''),
            'account_number_masked' => $account->account_number ? '••••' . substr((string) $account->account_number, -4) : '',
            'finance_coa_id' => (string) $account->finance_coa_id,
            'finance_coa_code' => (string) $account->coa_code,
            // ERP_RA_V1_I07_SNAPSHOT: additive canonical PT proof (legacy keys remain).
            'canonical_bank_coa_id' => (string) ($account->canonical_bank_coa_id ?? ''),
            'canonical_bank_coa_code' => (string) ($account->canonical_bank_coa_code ?? ''),
        ];
    }

    private function actorSnapshot(User $actor): array
    {
        return ['user_id' => (string) $actor->getKey(), 'name' => (string) ($actor->name ?? ''),
            'nisj' => (string) ($actor->nisj ?? '')];
    }

    private function transitionEvent(FundRequestV2 $doc, User $actor, string $action, string $next,
        string $key, string $fingerprint, string $reason, array $metadata): FundRequestV2Event
    {
        $previous = (string) $doc->status;
        $sequence = (int) $doc->lock_version + 1;
        $doc->forceFill(['status' => $next, 'lock_version' => $sequence, 'status_changed_at' => now()])->save();
        $event = new FundRequestV2Event();
        $event->forceFill([
            'request_id' => $doc->getKey(), 'sequence_no' => $sequence,
            'action_code' => $action, 'from_status' => $previous, 'to_status' => $next,
            'actor_user_id' => (string) $actor->getKey(), 'actor_snapshot' => $this->actorSnapshot($actor),
            'reason' => $reason !== '' ? $reason : null, 'idempotency_key' => $key,
            'operation_fingerprint' => $fingerprint, 'metadata' => $metadata, 'occurred_at' => now(),
        ])->save();
        return $event;
    }

    private function summary(FundRequestV2 $doc): array
    {
        return [
            'id' => (string) $doc->getKey(), 'request_number' => (string) $doc->request_number,
            'requester' => ['name' => (string) $doc->requester_name_snapshot,
                'nisj' => (string) $doc->requester_nisj_snapshot],
            'source_chamber' => (string) $doc->source_chamber, 'company_code' => (string) $doc->company_code,
            'scope_type' => (string) $doc->scope_type, 'outlet_id' => $doc->outlet_id,
            'category_code' => (string) $doc->category_code, 'status' => (string) $doc->status,
            'lock_version' => (int) $doc->lock_version, 'submitted_at' => $doc->submitted_at?->toIso8601String(),
        ];
    }
}
