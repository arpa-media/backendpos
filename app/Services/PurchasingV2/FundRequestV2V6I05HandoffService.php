<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2V6I05HandoffGate;
use App\Models\PurchasingV2\FundRequestV2;
use DomainException;

/** Read-only DB adapter. Does NOT alter the PRv2 state machine. */
final class FundRequestV2V6I05HandoffService
{
    private const TASK_FIELDS = [
        'id', 'request_id', 'step_code', 'round_no', 'status', 'decision', 'decided_at',
        'decided_by_user_id', 'assigned_role', 'assigned_access_level', 'assigned_user_id', 'metadata',
    ];
    private const EVENT_FIELDS = [
        'id', 'request_id', 'sequence_no', 'action_code', 'from_status', 'to_status', 'actor_user_id', 'metadata',
    ];

    public static function eagerLoad(FundRequestV2 $doc): void
    {
        $doc->loadMissing([
            'approvalTasks' => fn ($q) => $q->select(self::TASK_FIELDS),
            'events' => fn ($q) => $q->select(self::EVENT_FIELDS),
        ]);
    }

    /** @return array{ready:bool,path:string,reason:string} */
    public function inspect(FundRequestV2 $doc, string $actorId = '', bool $locked = false): array
    {
        if ($locked) {
            $tasks = $doc->approvalTasks()->lockForUpdate()->get(self::TASK_FIELDS)->toArray();
            $events = $doc->events()->orderBy('sequence_no')->get(self::EVENT_FIELDS)->toArray();
        } else {
            self::eagerLoad($doc);
            $tasks = $doc->approvalTasks->toArray();
            $events = $doc->events->toArray();
        }
        return FundRequestV2V6I05HandoffGate::inspect($doc->toArray(), $tasks, $events, $actorId);
    }

    public function assertReady(FundRequestV2 $doc, string $actorId, bool $locked = false): array
    {
        $result = $this->inspect($doc, $actorId, $locked);
        if (!$result['ready']) throw new DomainException('Handoff Finance PRv2 belum sah: ' . $result['reason']);
        return $result;
    }
}
