<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V7I07FinanceEvidence;
use App\Models\PurchasingV2\FundRequestV2;
use DomainException;

/** Only pur_v2_* relations. Pure evidence contract + locked DB adapter. */
final class FundRequestV2V7I07FinanceProofService
{
    private const TASK_FIELDS = [
        'id','request_id','step_code','round_no','status','decision','decided_at',
        'decided_by_user_id','assigned_role','assigned_access_level','assigned_user_id','metadata',
    ];
    private const EVENT_FIELDS = [
        'id','request_id','sequence_no','action_code','from_status','to_status',
        'actor_user_id','metadata',
    ];

    /** @return array{ready:bool,reason:string,path:string} */
    public function inspect(FundRequestV2 $doc, string $stage, string $actorId = '', bool $locked = false): array
    {
        if ($locked) {
            $tasks = $doc->approvalTasks()->lockForUpdate()->get(self::TASK_FIELDS)->toArray();
            $events = $doc->events()->orderBy('sequence_no')->get(self::EVENT_FIELDS)->toArray();
        } else {
            // Queue callers can preload both relations to avoid N+1 reads.
            $doc->loadMissing([
                'approvalTasks' => static fn ($q) => $q->select(self::TASK_FIELDS),
                'events' => static fn ($q) => $q->select(self::EVENT_FIELDS),
            ]);
            // I14: prior controllers may have already loaded a PARTIAL projection.
            // Check every evidence column on every row (not just one sentinel on
            // the first row). Reload once, with bounded select, when incomplete.
            // This prevents false rejection of a valid Executive -> Finance flow.
            // Missing database values still fail closed in the evidence policy.
            if (FundRequestV2V7I14EvidenceProjection::incomplete($doc->approvalTasks, self::TASK_FIELDS)) {
                $doc->load(['approvalTasks' => static fn ($q) => $q->select(self::TASK_FIELDS)]);
            }
            if (FundRequestV2V7I14EvidenceProjection::incomplete($doc->events, self::EVENT_FIELDS)) {
                $doc->load(['events' => static fn ($q) => $q->select(self::EVENT_FIELDS)]);
            }
            $tasks = $doc->approvalTasks->map(static fn ($task): array => $task->only(self::TASK_FIELDS))->all();
            $events = $doc->events->map(static fn ($event): array => $event->only(self::EVENT_FIELDS))->all();
        }
        return FundRequestV2V7I07FinanceEvidence::inspect($doc->toArray(), $tasks, $events, $stage, $actorId);
    }

    public function assertReady(FundRequestV2 $doc, string $stage, string $actorId = '', bool $locked = false): array
    {
        $proof = $this->inspect($doc, $stage, $actorId, $locked);
        if (!$proof['ready']) throw new DomainException('Bukti handoff PRv2 tidak sah: '.$proof['reason']);
        return $proof;
    }
}
