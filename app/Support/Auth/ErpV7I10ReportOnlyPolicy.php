<?php

declare(strict_types=1);

namespace App\Support\Auth;

/** Fail-closed role classification and exact path/method allowlist for report-only users. */
final class ErpV7I10ReportOnlyPolicy
{
    public static function classify(array $spatieRoles, ?string $accessRoleCode): ?string
    {
        $codes = $spatieRoles;
        if ($accessRoleCode !== null) $codes[] = $accessRoleCode;
        $found = [];
        foreach ($codes as $code) {
            $normalized = strtolower(trim((string) $code));
            $normalized = str_replace(['_', '-', ' '], '', $normalized);
            if ($normalized === 'stakeholder') $found['stakeholder'] = true;
            if ($normalized === 'observer') $found['observer'] = true;
        }
        if (count($found) > 1) return 'conflict';
        if (isset($found['stakeholder'])) return 'stakeholder';
        if (isset($found['observer'])) return 'observer';
        return null;
    }

    public static function allows(string $profile, string $method, string $path): bool
    {
        $method = strtoupper(trim($method));
        $path = trim($path, '/');
        if (!in_array($profile, ['stakeholder','observer','conflict'], true)) return false;
        // Login + account session management only; other modules are forbidden.
        if ($method === 'GET' && $path === 'api/v1/auth/me') return true;
        if ($method === 'POST' && $path === 'api/v1/auth/logout') return true;
        if ($profile === 'conflict') return false;
        if ($method !== 'GET' && $method !== 'HEAD') return false;
        $portal = $profile === 'stakeholder' ? 'omzet-report' : 'sales-report';
        $prefix = 'api/v1/report-portals/'.$portal.'/';
        if (!str_starts_with($path, $prefix)) return false;
        $suffix = substr($path, strlen($prefix));
        if (in_array($suffix, [
            'dashboard', 'dashboard/summary-download', 'ledger', 'recent-sales',
            'item-sold', 'item-by-product', 'item-by-variant', 'tax',
        ], true)) return true;
        return preg_match('/^sales\/[0-9A-Za-z_-]+$/D', $suffix) === 1;
    }
}
