<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use DomainException;

/**
 * ERP V6 I02 — one deterministic, side-effect-free pending-task contract.
 * Called by the queue, detail and locked decision transaction. Never grants
 * authority: every actor must separately pass MatrixAccessService and Spatie.
 */
final class FundRequestV2V6I02ExecutiveTaskGate
{
    public static function pendingTask(object $request, iterable $tasks): ?object
    {
        if ((string) ($request->mode ?? '') !== 'PENGAJUAN'
            || (string) ($request->status ?? '') !== 'SUBMITTED'
            || (string) ($request->source_chamber ?? '') === ''
            || (string) ($request->approval_chamber ?? '') !== (string) ($request->source_chamber ?? '')) {
            return null;
        }

        $candidate = null;
        foreach ($tasks as $task) {
            if ((string) ($task->step_code ?? '') !== 'EXECUTIVE'
                || (string) ($task->status ?? '') !== 'PENDING') continue;
            // Fail closed on duplicates rather than choosing an arbitrary row.
            if ($candidate !== null) return null;
            $candidate = $task;
        }
        if ($candidate === null
            || (string) ($candidate->id ?? '') === ''
            || (int) ($candidate->round_no ?? 0) < 1
            || (string) ($candidate->assigned_role ?? '') !== (string) ($request->approval_chamber ?? '')
            || (string) ($candidate->assigned_access_level ?? '') !== 'EXECUTIVE') {
            return null;
        }
        return $candidate;
    }

    public static function assertPending(object $request, iterable $tasks): object
    {
        $pending = self::pendingTask($request, $tasks);
        if ($pending === null) {
            throw new DomainException('Antrean Executive tidak valid atau sudah diproses. Muat ulang detail pengajuan.');
        }
        return $pending;
    }
}
