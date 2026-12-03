<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2ApprovalTask;
use App\Models\PurchasingV2\FundRequestV2Event;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * I21: SUPERSEDE an Executive APPROVE only before a downstream actor begins.
 * Never delete an approval/event, never reverse money or published documents.
 */
final class FundRequestV2ExecutiveAdminOverrideService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $access) {}

    /** @return array{can_override:bool,expected_version:?int} */
    public function eligibility(User $actor, string $id): array
    {
        $this->enabled();
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertCanAdminOverride($doc, $actor);
        $eligible = $this->state($doc) !== null;
        return [
            'can_override' => $eligible,
            'expected_version' => $eligible ? (int) $doc->lock_version : null,
        ];
    }

    /** @return array{replayed:bool,request_id:string,status:string,lock_version:int,event_id:string} */
    public function reverseApproval(User $actor, string $id, int $version, string $key, string $reason): array
    {
        $this->enabled();
        $reason = trim($reason);
        if ($version < 0 || !preg_match('/^[A-Za-z0-9:_.-]{8,100}$/D', $key)) {
            throw new DomainException('Versi atau idempotency key tidak valid.');
        }
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 2000) {
            throw new DomainException('Alasan override wajib 10 sampai 2000 karakter.');
        }
        $action = 'ADMIN_OVERRIDE_EXECUTIVE';
        $fingerprint = hash('sha256', json_encode([$id, $action, (string) $actor->getKey(), $reason], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $id, $version, $key, $reason, $action, $fingerprint): array {
            $doc = FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            // Checked again *inside* the transaction; no browser-provided PT/chamber is trusted.
            $this->access->assertCanAdminOverride($doc, $actor);

            $existing = FundRequestV2Event::query()->where('request_id', $id)
                ->where('idempotency_key', $key)->first();
            if ($existing) {
                if ((string) $existing->action_code !== $action
                    || !hash_equals((string) $existing->operation_fingerprint, $fingerprint)
                    || (string) $existing->actor_user_id !== (string) $actor->getKey()) {
                    throw new DomainException('Idempotency key digunakan untuk keputusan berbeda.');
                }
                return [
                    'replayed' => true, 'request_id' => $id, 'status' => (string) $doc->status,
                    'lock_version' => (int) $doc->lock_version, 'event_id' => (string) $existing->getKey(),
                ];
            }
            if ((int) $doc->lock_version !== $version) {
                throw new DomainException('Versi pengajuan berubah. Muat ulang riwayat persetujuan.');
            }
            $state = $this->state($doc, true);
            if ($state === null) {
                throw new DomainException('Override ditolak: persetujuan sudah ditindaklanjuti, atau status/tugas tidak valid. Gunakan proses koreksi Finance/GA.');
            }
            /** @var FundRequestV2ApprovalTask $executiveTask */
            $executiveTask = $state['executive'];
            /** @var FundRequestV2ApprovalTask $downstreamTask */
            $downstreamTask = $state['downstream'];
            $now = now();
            $actorSnapshot = [
                'user_id' => (string) $actor->getKey(),
                'name' => (string) ($actor->name ?? ''),
                'nisj' => (string) ($actor->nisj ?? ''),
            ];
            $originalMeta = (array) ($executiveTask->metadata ?? []);
            $executiveTask->forceFill([
                'status' => 'OVERRIDDEN',
                // Keep original APPROVE, actor, and approval timestamp for audit.
                'metadata' => [...$originalMeta,
                    'original_status' => 'APPROVED', 'overridden_at' => $now->toIso8601String(),
                    'overridden_by_user_id' => (string) $actor->getKey(),
                    'override_reason' => $reason,
                ],
            ])->save();
            $downstreamTask->forceFill([
                'status' => 'CANCELLED', 'decision' => 'CANCELLED',
                'decision_reason' => $reason, 'decided_by_user_id' => (string) $actor->getKey(),
                'actor_snapshot' => $actorSnapshot, 'decided_at' => $now,
            ])->save();
            $oldStatus = (string) $doc->status;
            $next = 'REJECTED_BY_EXECUTIVE';
            $newVersion = (int) $doc->lock_version + 1;
            $doc->forceFill([
                'status' => $next, 'lock_version' => $newVersion,
                'status_changed_at' => $now,
            ])->save();
            $event = new FundRequestV2Event();
            $event->forceFill([
                'id' => (string) Str::ulid(), 'request_id' => $id,
                'sequence_no' => $newVersion,
                'action_code' => $action, 'from_status' => $oldStatus,
                'to_status' => $next, 'actor_user_id' => (string) $actor->getKey(),
                'actor_snapshot' => $actorSnapshot, 'reason' => $reason,
                'idempotency_key' => $key, 'operation_fingerprint' => $fingerprint,
                'metadata' => [
                    'original_executive_event_id' => (string) $state['approval_event']->getKey(),
                    'executive_approval_task_id' => (string) $executiveTask->getKey(),
                    'cancelled_downstream_task_id' => (string) $downstreamTask->getKey(),
                    'original_executive_actor_id' => (string) $executiveTask->decided_by_user_id,
                ],
                'occurred_at' => $now,
            ])->save();
            return [
                'replayed' => false, 'request_id' => $id, 'status' => $next,
                'lock_version' => $newVersion, 'event_id' => (string) $event->getKey(),
            ];
        }, 3);
    }

    private function enabled(): void
    {
        if (config('purchasing_v2_i06.executive_decisions_enabled') !== true) {
            throw new AuthorizationException('Persetujuan Executive sedang dinonaktifkan.');
        }
    }

    /**
     * @return array{executive:FundRequestV2ApprovalTask,downstream:FundRequestV2ApprovalTask,approval_event:FundRequestV2Event}|null
     */
    private function state(FundRequestV2 $doc, bool $lock = false): ?array
    {
        if ((string) $doc->mode !== 'PENGAJUAN') return null;
        $expectedStep = match ((string) $doc->status) {
            'GA_REVIEW' => 'GA',
            'FINANCE_REVIEW' => 'FINANCE_REVIEW',
            default => null,
        };
        if ($expectedStep === null) return null;
        $base = FundRequestV2ApprovalTask::query()->where('request_id', $doc->getKey());
        if ($lock) $base->lockForUpdate();
        $tasks = $base->get();
        $approved = $tasks->where('step_code', 'EXECUTIVE')->sortByDesc('round_no')->first();
        if (!$approved || $approved->status !== 'APPROVED' || $approved->decision !== 'APPROVE'
            || !$approved->decided_at) return null;
        $pending = $tasks->where('status', 'PENDING');
        if ($pending->count() !== 1) return null;
        $downstream = $pending->first();
        if ($downstream->step_code !== $expectedStep || $downstream->decided_at !== null) return null;
        if ($tasks->where('step_code', 'EXECUTIVE')->where('status', 'PENDING')->count() > 0) return null;
        $query = FundRequestV2Event::query()->where('request_id', $doc->getKey())
            ->orderByDesc('sequence_no')->limit(2);
        if ($lock) $query->lockForUpdate();
        $events = $query->get();
        if ($events->count() !== 2) return null;
        $last = $events[0]; $approval = $events[1];
        if ((int) $last->sequence_no !== (int) $doc->lock_version
            || (string) $last->action_code !== ($expectedStep === 'GA' ? 'ROUTE_TO_GA' : 'ROUTE_TO_FINANCE')
            || (string) $approval->action_code !== 'EXECUTIVE_APPROVE'
            || (string) (($approval->metadata ?? [])['approval_task_id'] ?? '') !== (string) $approved->getKey()
            || (string) (($last->metadata ?? [])['approval_task_id'] ?? '') !== (string) $downstream->getKey()) return null;
        // No reversal if any downstream entity has been created, even if still in draft.
        foreach ([
            'pur_v2_finance_reviews', 'pur_v2_purchase_orders', 'pur_v2_disbursements',
            'pur_v2_realizations', 'pur_v2_ga_delegations', 'pur_v2_shortfalls',
            'pur_v2_surplus_returns', 'pur_v2_tax_reviews', 'pur_v2_final_reviews',
            'pur_v2_goods_receipts',
        ] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('request_id', $doc->getKey())->exists()) return null;
        }
        return ['executive' => $approved, 'downstream' => $downstream, 'approval_event' => $approval];
    }
}
