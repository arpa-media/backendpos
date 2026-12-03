<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

/** Pure, server-trusted identity predicate used by ERP V11 I02. */
final class ErpV11I02AdminPolicy
{
    /** @param array{role?:string,level?:string,active?:bool} $identity */
    public static function isAdmin(array $identity): bool
    {
        return ($identity['active'] ?? false) === true
            && strtoupper(trim((string) ($identity['role'] ?? ''))) === 'ADMIN'
            && strtoupper(trim((string) ($identity['level'] ?? ''))) === 'DEFAULT';
    }
}
