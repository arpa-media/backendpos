<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\UserAccessAssignment;
use App\Services\UserManagementService;
use Closure;
use Illuminate\Http\Request;
use RuntimeException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only selected API route signatures may use Matrix as authority in P03.
 * Every other route is delegated unchanged to its legacy middleware.
 * No Spatie grant, user ID, username, NISJ, or role name is an override.
 */
final class ErpFixV1I11P03MatrixDecision
{
    private const CACHE_KEY = '_erp_fix_v1_i11_p03_matrix_names';

    /** @return list<string> */
    public function configuredSignatures(): array
    {
        $raw = config('erp_fix_v1_i11_p03.route_signatures', []);
        if (! is_array($raw)) {
            throw new RuntimeException('I11-P03 SAFE STOP: route signatures must be an array');
        }

        $result = [];
        foreach ($raw as $value) {
            if (! is_string($value) || ! preg_match(
                '~^(GET|HEAD|POST|PUT|PATCH|DELETE) api/v1/[a-zA-Z0-9_./{}-]+$~D', $value
            ) || str_contains($value, '..') || str_contains($value, '//')) {
                throw new RuntimeException('I11-P03 SAFE STOP: invalid or non-exact canary route signature');
            }
            $result[] = $value;
        }

        return array_values(array_unique($result));
    }

    public function mode(): string
    {
        $mode = config('erp_fix_v1_i11_p03.mode', 'off');
        if (! is_string($mode) || ! in_array($mode, ['off', 'enforce'], true)) {
            throw new RuntimeException('I11-P03 SAFE STOP: mode must be off or enforce');
        }
        return $mode;
    }

    public function shouldEnforce(Request $request): bool
    {
        if ($this->mode() === 'off') {
            return false;
        }
        $allowlist = $this->configuredSignatures();
        $route = $request->route();
        if (! $route || $allowlist === []) {
            // Never enable all routes when no explicit canary was selected.
            return false;
        }

        $method = strtoupper((string) $request->method());
        $uri = ltrim((string) $route->uri(), '/');
        $signature = $method.' '.$uri;
        // GET routes also accept HEAD in Laravel: protect the same resource.
        $getEquivalent = $method === 'HEAD' ? 'GET '.$uri : '';
        if (! in_array($signature, $allowlist, true)
            && ($getEquivalent === '' || ! in_array($getEquivalent, $allowlist, true))) {
            return false;
        }

        if (config('auth.defaults.guard') !== 'web'
            || (bool) config('permission.teams', false)
            || ! is_array(config('auth.guards.web'))) {
            throw new RuntimeException('I11-P03 SAFE STOP: web guard required, Spatie teams disabled');
        }

        return true;
    }

    /** @param list<string> $required */
    public function enforce(Request $request, Closure $next, array $required): Response
    {
        $user = $request->user();
        if (! $user) {
            throw UnauthorizedException::notLoggedIn();
        }

        $names = [];
        foreach ($required as $value) {
            foreach (preg_split('/[|,]/', $value) ?: [] as $name) {
                $name = trim($name);
                if ($name !== '') {
                    $names[$name] = true;
                }
            }
        }
        $names = array_keys($names);
        if ($names === []) {
            throw UnauthorizedException::forPermissions(['i11_p03_empty_route_permission']);
        }

        $matrix = $this->matrixNames($request);
        foreach ($names as $name) {
            if (isset($matrix[$name])) {
                // Existing controller scope/period lock/SoD checks still apply.
                return $next($request);
            }
        }

        // No fallback to Spatie role/direct grants or stale Pinia snapshot.
        throw UnauthorizedException::forPermissions($names);
    }

    /** @return array<string, true> */
    private function matrixNames(Request $request): array
    {
        if ($request->attributes->has(self::CACHE_KEY)) {
            return $request->attributes->get(self::CACHE_KEY);
        }

        $user = $request->user();
        if (! $user || ! (bool) $user->is_active) {
            return [];
        }

        $assignments = UserAccessAssignment::query()
            ->with(['role.userType', 'level'])
            ->where('user_id', $user->getKey())->limit(2)->get();
        if ($assignments->count() !== 1) {
            return [];
        }
        $assignment = $assignments->first();
        if (! $assignment->role || ! (bool) $assignment->role->is_active
            || ($assignment->access_level_id !== null
                && (! $assignment->level || ! (bool) $assignment->level->is_active))) {
            return [];
        }

        $permissions = app(UserManagementService::class)->matrixPermissionNamesForUser($user);
        $mapped = array_fill_keys(array_filter($permissions, 'is_string'), true);
        $request->attributes->set(self::CACHE_KEY, $mapped);
        return $mapped;
    }
}
