<?php

namespace App\Services\Purchasing;

use App\Models\User;
use App\Services\Security\ErpFixV1I10MatrixAuthority;

class OrderApprovalPolicy
{
    public function __construct(private readonly FundRequestApprovalPolicy $identityResolver)
    {
    }

    /** @return array<string, mixed> */
    public function evaluate(User $user, array $definition, string $step): array
    {
        $step = strtoupper(trim($step));
        $permissionSuffix = $step === 'FINANCE_APPROVAL_2'
            ? 'approve_finance_2'
            : 'approve_finance_1';
        $permission = (string) $definition['permission'] . '.' . $permissionSuffix;

        $allowed = in_array($step, ['FINANCE_APPROVAL_1', 'FINANCE_APPROVAL_2'], true)
            && app(ErpFixV1I10MatrixAuthority::class)->hasMatrixPermission($user, $permission);

        return [
            'allowed' => $allowed,
            'reason' => $allowed ? null : 'Permission tahap Finance belum diberikan di Access Matrix dan Spatie web.',
            'step' => $step,
            'requirement_label' => $step === 'FINANCE_APPROVAL_2' ? 'Approver Finance' : 'Reviewer Finance',
            'permission' => $permission,
            'actor_identity' => $this->identityResolver->identity($user),
        ];
    }

    public function isFinanceActor(User $user): bool
    {
        $authority = app(ErpFixV1I10MatrixAuthority::class);
        // A role/label is identity context, not an independent permission.
        return ($authority->hasRoleCode($user, 'FINANCE') || $authority->isAdministrator($user))
            && $authority->hasMatrixPermission($user, 'purchasing.fund_request.view');
    }

    public function isAdministrator(User $user): bool
    {
        return app(ErpFixV1I10MatrixAuthority::class)->isAdministrator($user);
    }
}
