<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Domain\PurchasingV2\FundRequestV2V7I04ExecutiveTaskContract as TaskGate;
use App\Domain\PurchasingV2\FundRequestV2V7I06QueueContract as QueueContract;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2ApprovalTask;
use App\Models\PurchasingV2\FundRequestV2Event;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * I06 narrowly scoped decision engine. Never opens generic I02 write flags.
 * Every decision requires Access Matrix + Spatie + V6 assigned PT/chamber policy.
 * A single locked database transaction updates task, status and audit events.
 */
final class FundRequestV2ExecutiveService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $access) {}

    /** @return array{items:array,has_more:bool,scan_truncated:bool} */
    public function queue(User $actor, ?string $company = null, ?string $chamber = null, ?string $mode = 'PENGAJUAN'): array
    {
        // ERP_PRV2_APPROVAL_I01_QUEUE: safer bounded scan after strict per-document authorization.
        $this->enabled();
        $allowSelf = app(FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
            && (bool) config('erp_v11_i02.admin_self_approval_enabled', false);
        return (new FundRequestV2ApprovalI01QueueService())->read(
            $actor, $company, $chamber,
            fn (FundRequestV2 $document): bool => $this->mayViewExecutive($actor, $document),
            fn (FundRequestV2 $document): array => [
                ...$this->summary($document),
                // ERP V8 I04: the queue, detail, and locked POST must agree on
                // the SINGLE pending task being available to this actor.
                'can_decide' => (string) $document->mode === 'PENGAJUAN'
                    && QueueContract::pendingForActor($document, $document->approvalTasks, (string) $actor->getKey(), $allowSelf) !== null
                    && $this->mayApprove($actor, $document),
                'can_process_reimburse' => (string) $document->mode === 'REIMBURSE' && $this->mayApprove($actor, $document),
                'decision_path' => QueueContract::decisionPath($document),
            ],
            $mode,
        );
    }

    public function show(User $actor, string $id): array
    {
        $this->enabled();
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertCanViewExecutiveDocument($doc, $actor);
        if ((string) $doc->mode === 'REIMBURSE') {
            // Reimburse has its own documents and locked I16 decision endpoint.
            // Never pretend it is a Purchase Request with pur_v2_request_items.
            $detail = app(FundRequestV2ReimburseService::class)->show($actor, $id);
            $tasks = $doc->approvalTasks()->where('step_code', 'REIMBURSE_EXECUTIVE')
                ->where('status', 'PENDING')->limit(2)->get();
            $allowSelf = app(FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
                && (bool) config('erp_v11_i02.admin_self_approval_enabled', false);
            $pending = QueueContract::pendingForActor($doc, $tasks, (string) $actor->getKey(), $allowSelf);
            $canDecide = $pending !== null && $this->mayApprove($actor, $doc);
            return [...$detail, 'approval' => [
                'can_decide' => false, // Existing I06 Vue form posts PENGAJUAN only
                'can_process_reimburse' => $canDecide,
                'decision_authority' => $canDecide ? $this->access->executiveDecisionAuthority($doc, $actor) : 'READ_ONLY',
                'stage' => $pending ? 'EXECUTIVE' : (string) $doc->status,
                'decision_path' => QueueContract::decisionPath($doc),
                'message' => $canDecide ? 'Gunakan approval Reimburse PRv2.' : 'Tidak ada task Executive Reimburse yang bisa diproses.',
            ]];
        }
        $doc->load(['items' => fn ($q) => $q->orderBy('line_no'), 'events' => fn ($q) => $q->orderBy('sequence_no'),
            'approvalTasks' => fn ($q) => $q->where('step_code', 'EXECUTIVE')->where('status', 'PENDING')]);
        // ERP V8 I04: a generic pending task is insufficient. Honour an
        // assigned_user_id and reject ambiguous/duplicate tasks in detail,
        // exactly as the existing queue and POST mutation already do.
        $allowSelf = app(FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
            && (bool) config('erp_v11_i02.admin_self_approval_enabled', false);
        $pending = QueueContract::pendingForActor($doc, $doc->approvalTasks, (string) $actor->getKey(), $allowSelf);
        $canDecide = $pending !== null && $this->mayApprove($actor, $doc);
        $authority = $canDecide ? $this->access->executiveDecisionAuthority($doc, $actor) : 'READ_ONLY';
        $docs = DB::table('pur_v2_request_attachments')->where('request_id', $id)
            ->get(['id','document_type','original_name','mime_type','size_bytes']);
        return [
            ...$this->summary($doc),
            'request_note' => (string) (($doc->context_snapshot ?? [])['request_note'] ?? ''),
            'ga_ticket_reference' => (string) (($doc->context_snapshot ?? [])['ga_ticket_reference'] ?? ''),
            'items' => $doc->items->map(fn ($i) => [
                'item_name' => (string) $i->item_name, 'qty' => (string) $i->qty,
                'uom' => (string) $i->uom, 'estimated_unit_price' => $i->estimated_unit_price === null ? null : (string) $i->estimated_unit_price,
                'estimated_total' => $i->estimated_total === null ? null : (string) $i->estimated_total,
                'notes' => (string) $i->notes,
            ])->all(),
            'documents' => $docs->map(fn ($d) => [
                'id' => (string) $d->id, 'document_type' => (string) $d->document_type,
                'original_name' => (string) $d->original_name, 'mime_type' => (string) $d->mime_type,
                'size_bytes' => (int) $d->size_bytes,
            ])->all(),
            'timeline' => $doc->events->map(fn ($e) => [
                'action' => (string) $e->action_code, 'from_status' => (string) $e->from_status,
                'status' => (string) $e->to_status, 'actor' => (array) ($e->actor_snapshot ?? []),
                'reason' => (string) ($e->reason ?? ''), 'at' => $e->occurred_at?->toIso8601String(),
            ])->all(),
            'pending_task' => $pending ? [
                'id' => (string) $pending->getKey(),
                'round_no' => (int) $pending->round_no,
                'status' => (string) $pending->status,
            ] : null,
            'approval' => [
                // Informative state only. POST always rechecks authorization,
                // expected version, and the locked task under the DB transaction.
                'can_decide' => $pending !== null && $canDecide,
                'decision_authority' => $authority,
                'requires_override_reason' => $canDecide && $authority !== 'CHAMBER',
                'stage' => $pending ? 'EXECUTIVE' : (string) $doc->status,
                'message' => $pending === null
                    ? 'Tidak ada satu task Executive pending yang tersedia untuk akun ini. Periksa assignment/status task.'
                    : (!$canDecide
                        ? 'Akses hanya-baca: permission Process/Edit Executive chamber diperlukan.'
                        : 'Menunggu keputusan Executive chamber.'),
            ],
        ];
    }

    /** @return array{replayed:bool,request:array,event_id:string} */
    public function decide(User $actor, string $id, string $decision, int $expectedVersion, string $key, ?string $reason): array
    {
        $this->enabled();
        $decision = strtoupper(trim($decision));
        if (!in_array($decision, ['APPROVE', 'REJECT'], true)) throw new DomainException('Keputusan tidak valid.');
        $reason = trim((string) $reason);
        if ($decision === 'REJECT' && (mb_strlen($reason) < 5 || mb_strlen($reason) > 2000)) {
            throw new DomainException('Alasan penolakan wajib diisi minimal 5 karakter (maksimal 2000).');
        }
        if (mb_strlen($reason) > 2000) throw new DomainException('Catatan melebihi 2000 karakter.');
        $this->assertRequestInput($id, $expectedVersion, $key);
        $action = $decision === 'APPROVE' ? 'EXECUTIVE_APPROVE' : 'EXECUTIVE_REJECT';
        $fingerprint = self::fingerprint($id, $action, (string) $actor->getKey(), $reason);
        return DB::transaction(function () use ($actor, $id, $decision, $expectedVersion, $key, $reason, $action, $fingerprint): array {
            $doc = FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->access->assertCanView($doc, $actor);
            $this->access->authorize($doc, $action, (string) $actor->getKey());
            $authority = $this->access->executiveDecisionAuthority($doc, $actor);
            // Central cross-chamber and ADMIN/DEFAULT override MUST give
            // explicit justification, including when APPROVE is chosen.
            if ($authority !== 'CHAMBER' && mb_strlen($reason) < 10) {
                throw new DomainException('Alasan override minimal 10 karakter, termasuk saat menyetujui.');
            }
            $old = FundRequestV2Event::query()->where('request_id', $id)->where('idempotency_key', $key)->first();
            if ($old) {
                if (!hash_equals((string) $old->operation_fingerprint, $fingerprint)
                    || (string) $old->actor_user_id !== (string) $actor->getKey()) {
                    throw new DomainException('Idempotency key digunakan untuk keputusan berbeda.');
                }
                return ['replayed' => true, 'request' => $this->summary($doc), 'event_id' => (string) $old->id];
            }
            if ((int) $doc->lock_version !== $expectedVersion) {
                throw new DomainException('Versi pengajuan berubah. Muat ulang sebelum menyetujui.');
            }
            if ($doc->mode !== 'PENGAJUAN' || $doc->status !== 'SUBMITTED') {
                throw new DomainException('Pengajuan tidak sedang menunggu persetujuan Executive.');
            }
            $task = FundRequestV2ApprovalTask::query()->where('request_id', $id)
                ->where('step_code', 'EXECUTIVE')->where('status', 'PENDING')
                ->lockForUpdate()->get();
            // Same stage/task gate as the Executive queue and document detail.
            // The SELECT ... FOR UPDATE above prevents two decisions racing.
            $pending = TaskGate::assertPending($doc, $task);
            if ($pending->assigned_user_id !== null
                && (string) $pending->assigned_user_id !== (string) $actor->getKey()) {
                throw new AuthorizationException('Task Executive ditugaskan kepada pengguna lain.');
            }
            $next = Machine::next((string) $doc->status, $action, (string) $doc->category_code, (string) $doc->mode);
            $pending->forceFill([
                'status' => $decision === 'APPROVE' ? 'APPROVED' : 'REJECTED',
                'decision' => $decision, 'decision_reason' => $reason !== '' ? $reason : null,
                'decided_by_user_id' => (string) $actor->getKey(), 'actor_snapshot' => $this->actorSnapshot($actor),
                'decided_at' => now(),
            ])->save();
            $event = $this->transitionEvent($doc, $actor, $action, $next, $key, $fingerprint, $reason, [
                'approval_task_id' => (string) $pending->getKey(), 'round_no' => (int) $pending->round_no,
                'decision_authority' => $authority,
                'source_company_code' => (string) $doc->company_code,
                'source_chamber' => (string) $doc->source_chamber,
                'override_justification' => $authority !== 'CHAMBER' ? $reason : null,
            ]);
            if ($decision === 'APPROVE') {
                $isGa = in_array((string) $doc->category_code, ['ASSET', 'SERVICE'], true);
                $routeAction = $isGa ? 'ROUTE_TO_GA' : 'ROUTE_TO_FINANCE';
                $routeStatus = Machine::next((string) $doc->status, $routeAction, (string) $doc->category_code, (string) $doc->mode);
                $nextTask = new FundRequestV2ApprovalTask();
                $nextTask->forceFill([
                    'request_id' => $doc->getKey(),
                    'step_code' => $isGa ? 'GA' : 'FINANCE_REVIEW',
                    'round_no' => 1, 'status' => 'PENDING',
                    'assigned_role' => $isGa ? 'GENERAL_AFFAIR' : 'FINANCE',
                    'assigned_access_level' => $isGa ? null : 'REVIEWER',
                    'metadata' => [
                        'source_chamber' => (string) $doc->source_chamber,
                        'company_code' => (string) $doc->company_code,
                        'origin_executive_event_id' => (string) $event->getKey(),
                    ],
                ])->save();
                $this->transitionEvent($doc, $actor, $routeAction, $routeStatus,
                    $key . ':route', self::fingerprint($id, $routeAction, (string) $actor->getKey(), ''), '',
                    ['automated_route' => true, 'approval_task_id' => (string) $nextTask->getKey()]);
            }
            return ['replayed' => false, 'request' => $this->summary($doc), 'event_id' => (string) $event->getKey()];
        }, 3);
    }

    /** Requester explicitly reopens a rejected executive request for correction in I05. */
    public function reopen(User $actor, string $id, int $expectedVersion, string $key): array
    {
        if (config('purchasing_v2_i06.requester_revision_enabled') !== true) {
            throw new AuthorizationException('Fitur revisi Pengajuan Dana sedang dinonaktifkan.');
        }
        $this->assertRequestInput($id, $expectedVersion, $key);
        $fingerprint = self::fingerprint($id, 'REVISE_REQUEST', (string) $actor->getKey(), '');
        return DB::transaction(function () use ($actor, $id, $expectedVersion, $key, $fingerprint): array {
            $doc = FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->access->assertCanView($doc, $actor);
            $this->access->authorize($doc, 'REVISE_REQUEST', (string) $actor->getKey());
            $old = FundRequestV2Event::query()->where('request_id', $id)->where('idempotency_key', $key)->first();
            if ($old) {
                if (!hash_equals((string) $old->operation_fingerprint, $fingerprint)
                    || (string) $old->actor_user_id !== (string) $actor->getKey()) {
                    throw new DomainException('Idempotency key digunakan untuk aksi berbeda.');
                }
                return ['replayed' => true, 'request' => $this->summary($doc)];
            }
            if ((int) $doc->lock_version !== $expectedVersion) {
                throw new DomainException('Versi pengajuan berubah. Muat ulang sebelum melakukan revisi.');
            }
            if ($doc->mode !== 'PENGAJUAN' || $doc->status !== 'REJECTED_BY_EXECUTIVE') {
                throw new DomainException('Hanya pengajuan yang ditolak Executive yang dapat direvisi.');
            }
            $next = Machine::next((string) $doc->status, 'REVISE_REQUEST', (string) $doc->category_code, (string) $doc->mode);
            $this->transitionEvent($doc, $actor, 'REVISE_REQUEST', $next, $key, $fingerprint, '', ['reopened_for_revision' => true]);
            return ['replayed' => false, 'request' => $this->summary($doc)];
        }, 3);
    }

    public function privateAttachment(User $actor, string $id, string $attachmentId): object
    {
        $this->enabled();
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertCanViewExecutiveDocument($doc, $actor);
        $file = DB::table('pur_v2_request_attachments')->where('request_id', $id)->where('id', $attachmentId)->first();
        if (!$file || $file->storage_disk !== 'local'
            || !str_starts_with((string) $file->storage_path, 'purchasing_v2/' . $id . '/')
            || !Storage::disk('local')->exists($file->storage_path)) {
            throw new DomainException('Dokumen tidak ditemukan.');
        }
        return $file;
    }

    public function pr(User $actor, string $id): FundRequestV2
    {
        $this->enabled();
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertCanViewExecutiveDocument($doc, $actor);
        if ($doc->status === 'DRAFT') throw new DomainException('PR belum diterbitkan.');
        return $doc->load(['items' => fn ($q) => $q->orderBy('line_no')]);
    }

    private function mayViewExecutive(User $actor, FundRequestV2 $doc): bool
    {
        try {
            $this->access->assertCanViewExecutiveDocument($doc, $actor);
            return true;
        } catch (AuthorizationException|DomainException) {
            return false;
        }
    }

    private function mayApprove(User $actor, FundRequestV2 $doc): bool
    {
        try {
            $this->access->assertCanView($doc, $actor);
            $this->access->authorize($doc, 'EXECUTIVE_APPROVE', (string) $actor->getKey());
            return true;
        } catch (AuthorizationException|DomainException) {
            return false;
        }
    }

    private function enabled(): void
    {
        if (config('purchasing_v2_i06.executive_decisions_enabled') !== true) {
            throw new AuthorizationException('Persetujuan Executive sedang dinonaktifkan.');
        }
    }

    private static function fingerprint(string $id, string $action, string $actorId, string $reason): string
    {
        return hash('sha256', json_encode([$id, $action, $actorId, $reason], JSON_THROW_ON_ERROR));
    }

    public static function assertRequestInput(string $id, int $version, string $key): void
    {
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $id) !== 1 || $version < 0
            || preg_match('/^[A-Za-z0-9:_.-]{8,100}$/D', $key) !== 1) {
            throw new DomainException('ID request, versi, atau idempotency key tidak valid.');
        }
    }

    private function actorSnapshot(User $actor): array
    {
        return [
            'user_id' => (string) $actor->getKey(),
            'name' => (string) ($actor->name ?? ''),
            'nisj' => (string) ($actor->nisj ?? ''),
        ];
    }

    private function transitionEvent(FundRequestV2 $doc, User $actor, string $action, string $next,
        string $key, string $fingerprint, string $reason, array $metadata): FundRequestV2Event
    {
        $previous = (string) $doc->status;
        $sequence = (int) $doc->lock_version + 1;
        $doc->forceFill([
            'status' => $next, 'lock_version' => $sequence, 'status_changed_at' => now(),
        ])->save();
        $event = new FundRequestV2Event();
        $event->forceFill([
            'request_id' => $doc->getKey(), 'sequence_no' => $sequence,
            'action_code' => $action, 'from_status' => $previous, 'to_status' => $next,
            'actor_user_id' => (string) $actor->getKey(),
            'actor_snapshot' => $this->actorSnapshot($actor),
            'reason' => $reason !== '' ? $reason : null,
            'idempotency_key' => $key, 'operation_fingerprint' => $fingerprint,
            'metadata' => $metadata, 'occurred_at' => now(),
        ])->save();
        return $event;
    }

    private function summary(FundRequestV2 $doc): array
    {
        return [
            'id' => (string) $doc->getKey(),
            'request_number' => (string) $doc->request_number,
            'mode' => (string) $doc->mode,
            'requester' => ['name' => (string) $doc->requester_name_snapshot,
                'nisj' => (string) $doc->requester_nisj_snapshot],
            'source_chamber' => (string) $doc->source_chamber,
            'company_code' => (string) $doc->company_code,
            'scope_type' => (string) $doc->scope_type,
            'outlet_id' => (string) ($doc->outlet_id ?? ''),
            'category_code' => (string) $doc->category_code,
            'status' => (string) $doc->status,
            'workflow_stage' => match ((string) $doc->status) {
                'SUBMITTED' => 'EXECUTIVE',
                'GA_REVIEW' => 'GENERAL_AFFAIR',
                'FINANCE_REVIEW' => 'FINANCE_REVIEW',
                'REJECTED_BY_EXECUTIVE' => 'REQUESTER_REVISION',
                default => (string) $doc->status,
            },
            'lock_version' => (int) $doc->lock_version,
            'submitted_at' => $doc->submitted_at?->toIso8601String(),
        ];
    }
}
