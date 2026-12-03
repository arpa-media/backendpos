<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use DomainException;

/**
 * Pure, read-only I06 queue contract. Only pur_v2_requests may be scanned.
 * The V7 I05 Matrix gate is STILL required for view/process: this is not a grant.
 */
final class FundRequestV2V7I06QueueContract
{
    public static function mode(?string $value): string
    {
        $mode = strtoupper(trim((string) ($value ?? 'PENGAJUAN')));
        if ($mode === '') $mode = 'PENGAJUAN';
        if (!in_array($mode, ['PENGAJUAN', 'REIMBURSE', 'ALL'], true)) {
            throw new DomainException('Mode antrean PRv2 tidak valid.');
        }
        return $mode;
    }

    /** @return list<string> */
    public static function modes(string $mode): array
    {
        return match (self::mode($mode)) {
            'PENGAJUAN' => ['PENGAJUAN'],
            'REIMBURSE' => ['REIMBURSE'],
            default => ['PENGAJUAN', 'REIMBURSE'],
        };
    }

    /** @return list<string> */
    public static function steps(string $mode): array
    {
        return match (self::mode($mode)) {
            'PENGAJUAN' => ['EXECUTIVE'],
            'REIMBURSE' => ['REIMBURSE_EXECUTIVE'],
            default => ['EXECUTIVE', 'REIMBURSE_EXECUTIVE'],
        };
    }

    public static function pendingForActor(object $doc, iterable $tasks, string $actorId,
        bool $allowAdminSelfApproval = false): ?object
    {
        // I03: compatibility flag is ignored; even ADMIN may not decide own request.
        if ($actorId === '' || (string) ($doc->requester_user_id ?? '') === $actorId
            || !in_array((string) ($doc->mode ?? ''), ['PENGAJUAN', 'REIMBURSE'], true)
            || (string) ($doc->status ?? '') !== 'SUBMITTED') return null;
        $task = FundRequestV2V7I04ExecutiveTaskContract::pendingTask($doc, $tasks);
        if ($task === null) return null;
        $assigned = (string) ($task->assigned_user_id ?? '');
        return $assigned === '' || $assigned === $actorId ? $task : null;
    }

    public static function decisionPath(object $doc): string
    {
        if ((string) ($doc->mode ?? '') === 'REIMBURSE') {
            return '/purchasing-v2/i16/reimburse/requests/' . (string) ($doc->id ?? '') . '/decision/EXECUTIVE';
        }
        if ((string) ($doc->mode ?? '') === 'PENGAJUAN') {
            return '/purchasing-v2/i06/executive/requests/' . (string) ($doc->id ?? '') . '/decision';
        }
        throw new DomainException('Mode PRv2 tidak valid.');
    }
}
