<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

/**
 * Pure I05 V7 policy: one approval permission per PRv2 source chamber.
 * No V17 nomination, no global override, no legacy PR data.
 * The adapter must supply trusted DB identity and live Matrix + Spatie evidence.
 */
final class FundRequestV2V7I05ChamberDecisionPolicy
{
    /**
     * @param array{role?:string,level?:string,active?:bool} $identity
     * @param array{matrix_view?:bool,matrix_process?:bool,spatie_view?:bool,spatie_process?:bool} $evidence
     * @return array{can_view:bool,can_process:bool,authority:?string}
     */
    public static function capabilities(array $identity, string $chamber, array $evidence,
        string $actorId, string $requesterId, bool $allowAdminSelfApproval = false): array
    {
        $deny = ['can_view' => false, 'can_process' => false, 'authority' => null];
        if ($actorId === '' || $requesterId === '') return $deny;
        $self = hash_equals($actorId, $requesterId);
        $admin = strtoupper(trim((string) ($identity['role'] ?? ''))) === 'ADMIN'
            && strtoupper(trim((string) ($identity['level'] ?? ''))) === 'DEFAULT';
        // ERP-FIX-V1-I03: deprecated sixth argument is retained for compatibility.
        // Neither config nor ADMIN can bypass separation of duties.
        if ($self) return $deny;
        $view = FundRequestV2V7I01ApprovalPolicy::permits($identity, $chamber, $evidence);
        if (!$view) return $deny;
        $process = FundRequestV2V7I01ApprovalPolicy::permits(
            $identity, $chamber, $evidence, true, $actorId, $requesterId);
        return ['can_view' => true, 'can_process' => $process,
            'authority' => $process ? ($admin ? 'ADMIN_DEFAULT_OVERRIDE' : 'CHAMBER') : null];
    }
}
