<?php

namespace App\Support;

use Illuminate\Support\Facades\Route;

/**
 * ERP-UM-V1-I04-HF01. Narrow role-level bridge for an existing HR dashboard
 * View grant. NEVER grants arbitrary HR permissions or overrides a deny.
 */
final class ErpUmV1I04HrDashboardBridge
{
    private static bool $resolved = false;
    private static ?string $permission = null;

    /** Inspect the live Laravel route, not a guessed permission name. */
    public static function requiredViewPermission(): ?string
    {
        if (self::$resolved) {
            return self::$permission;
        }
        self::$resolved = true;

        $matching = collect(Route::getRoutes())->filter(static function ($route): bool {
            return ltrim((string) $route->uri(), '/') === 'api/v1/human-resource/dashboard'
                && in_array('GET', $route->methods(), true);
        });
        if ($matching->count() !== 1) {
            return null;
        }

        $rules = [];
        foreach ($matching->first()->gatherMiddleware() as $middleware) {
            $entry = (string) $middleware;
            $lower = strtolower($entry);
            if (str_starts_with($lower, 'permission:') || str_contains($lower, 'permissionmiddleware:')) {
                $arguments = substr($entry, strpos($entry, ':') + 1);
                [$names, $guard] = array_pad(explode(',', $arguments, 2), 2, '');
                $actualGuard = (string) config('auth.defaults.guard', 'web');
                if (trim($guard) !== '' && trim($guard) !== $actualGuard) {
                    return null;
                }
                $rules[] = array_filter(array_map('trim', explode('|', $names)));
            }
        }
        // Two AND-ed permission middlewares (or none): do not try to guess.
        if (count($rules) !== 1) {
            return null;
        }
        $candidates = array_values(array_filter($rules[0], static function ($name): bool {
            return preg_match('/^(?:hr|human[._-]?resource)[._-]/i', (string) $name)
                && preg_match('/(?:dashboard|view|read)/i', (string) $name)
                && ! preg_match('/(?:approve|create|delete|edit|update|write|manage|payroll|salary|finance)/i', (string) $name);
        }));
        if (count($candidates) !== 1) {
            return null;
        }
        self::$permission = (string) $candidates[0];
        return self::$permission;
    }

    public static function permissionsForSnapshot(array $access): array
    {
        if (strtoupper((string) data_get($access, 'role.code')) !== 'ADMIN'
            || strtoupper((string) data_get($access, 'level.code')) !== 'DEFAULT') {
            return [];
        }
        $portalAllowed = collect($access['portals'] ?? [])->contains(static fn ($portal): bool =>
            (string) ($portal['code'] ?? '') === 'human-resource' && (bool) ($portal['can_view'] ?? false));
        $dashboardAllowed = collect($access['menus'] ?? [])->contains(static fn ($menu): bool =>
            (string) ($menu['path'] ?? '') === '/portal/human-resource/dashboard'
            && (string) ($menu['portal_code'] ?? '') === 'human-resource'
            && (bool) ($menu['can_view'] ?? false));
        if (! $portalAllowed || ! $dashboardAllowed) {
            return [];
        }
        $required = self::requiredViewPermission();
        return $required === null ? [] : [$required];
    }
}
