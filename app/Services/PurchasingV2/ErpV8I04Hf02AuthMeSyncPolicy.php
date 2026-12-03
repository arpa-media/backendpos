<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

/**
 * ERP V8 I04-HF02: prevent destructive auth/me permission re-sync for a
 * CURRENTLY ACTIVE Executive. A verified role/level must come from the
 * server-side V7 Matrix identity resolver, never from query params/token.
 *
 * Pure policy. Does not authorize approval, grant permission or write DB.
 */
final class ErpV8I04Hf02AuthMeSyncPolicy
{
    /** @param array<string,mixed> $identity */
    public static function shouldSynchronize(array $identity, bool $featureEnabled): bool
    {
        if (!$featureEnabled) {
            return true;
        }

        $active = ($identity['active'] ?? false) === true;
        $role = strtoupper(trim((string) ($identity['role'] ?? '')));
        $level = trim((string) ($identity['level'] ?? ''));
        $roleId = trim((string) ($identity['role_id'] ?? ''));
        $levelId = trim((string) ($identity['level_id'] ?? ''));

        return !($active && $role === 'EXECUTIVE'
            && $level !== '' && $roleId !== '' && $levelId !== '');
    }
}
