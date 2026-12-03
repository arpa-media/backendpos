<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

/**
 * I20 business authority for the terminal Finance Approval stage.
 *
 * A task's assignment is workflow metadata, never a grant of authority.
 * Only an active EXECUTIVE/APPROVER actor with the live Matrix,
 * Spatie, PT/outlet and separation-of-duties gates may consume it.
 * Previously issued FINANCE/APPROVER tasks are accepted read-only as legacy
 * routing evidence; they are not rewritten, backfilled or made actionable by
 * FINANCE/APPROVER accounts.
 */
final class FundRequestV2I20FinanceApproverContract
{
    public const ROLE = 'EXECUTIVE';
    public const LEVEL = 'APPROVER'; // ERP-PD-FIX-V1-I20-HF01

    public static function actor(string $role, string $level): bool
    {
        return strtoupper(trim($role)) === self::ROLE
            && strtoupper(trim($level)) === self::LEVEL;
    }

    public static function pendingTask(string $role, string $level): bool
    {
        return ($role === self::ROLE && $level === self::LEVEL)
            || ($role === 'FINANCE' && $level === 'APPROVER');
    }

    /** @param list<array<string,mixed>> $tasks */
    public static function exactlyOnePending(array $tasks, string $step, string $actorId): bool
    {
        $pending = array_values(array_filter($tasks, static fn (array $task): bool =>
            ($task['step_code'] ?? '') === $step && ($task['status'] ?? '') === 'PENDING'));
        if (count($pending) !== 1) return false;
        $task = $pending[0];
        return self::pendingTask((string) ($task['assigned_role'] ?? ''),
            (string) ($task['assigned_access_level'] ?? ''))
            && ($actorId === '' || empty($task['assigned_user_id'])
                || (string) $task['assigned_user_id'] === $actorId);
    }
}
