<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Models\UserAccessAssignment;
use App\Support\FixPos3I01SquadLookupContract as Contract;

/**
 * Exact lookup authorization only. No role-name exception, permission writes,
 * assignment repair, or report snapshot hydration.
 */
final class FixPos3I01SquadLookupAccess
{
    public function __construct(private readonly UserManagementService $management)
    {
    }

    public function status(?User $user): string
    {
        if ($user === null) return 'AUTH_REQUIRED';
        if (!(bool) $user->is_active) return 'ACCOUNT_INACTIVE';

        $assignments = UserAccessAssignment::query()->with(['role.userType', 'level'])
            ->where('user_id', $user->getKey())->limit(2)->get();
        if ($assignments->count() !== 1) return 'ASSIGNMENT_MISSING_OR_AMBIGUOUS';
        $assignment = $assignments->first();
        if (!(bool) ($assignment->role?->is_active ?? false)
            || ($assignment->access_level_id !== null && !(bool) ($assignment->level?->is_active ?? false))) {
            return 'ASSIGNMENT_INACTIVE';
        }

        // Same effective visibility/level override used by User Management.
        // Passing the already resolved assignment with readOnly=true prevents
        // ensureAccessAssignment() or catalog repair from running on a read.
        $snapshot = $this->management->buildSessionAccess($user, $assignment, true);
        return Contract::matrixAllows($snapshot) ? 'ALLOWED' : 'MATRIX_DENIED';
    }
}
