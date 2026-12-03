<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\UserAccessAssignment;
use App\Services\UserManagementService;
use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpFoundation\Response;

/**
 * ERP-FIX V1 I09: access to the Access Matrix editor itself must not depend
 * on a stale Spatie pivot, otherwise its operator cannot repair pivot drift.
 * This is a read-only, exact role+level Matrix gate for UM routes, NOT an
 * administrator override or permission writer. Other API routes are unchanged.
 */
final class ErpFixV1I09MatrixPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        if (! $user) {
            throw UnauthorizedException::notLoggedIn();
        }
        if (! (bool) $user->is_active || ! in_array($permission, [
            'user_management.view', 'user_management.edit',
        ], true)) {
            throw UnauthorizedException::forPermissions([$permission]);
        }

        // Fail closed on duplicate/missing assignments and inactive role/level.
        // Never synthesize an ADMIN assignment from the user's Spatie role.
        $assignments = UserAccessAssignment::query()
            ->with(['role.userType', 'level'])
            ->where('user_id', $user->getKey())->limit(2)->get();
        if ($assignments->count() !== 1) {
            throw UnauthorizedException::forPermissions([$permission]);
        }
        $assignment = $assignments->first();
        if (! $assignment->role || ! (bool) $assignment->role->is_active
            || ($assignment->access_level_id !== null
                && (! $assignment->level || ! (bool) $assignment->level->is_active))) {
            throw UnauthorizedException::forPermissions([$permission]);
        }

        $access = app(UserManagementService::class)->buildSessionAccess($user, $assignment, true);
        foreach (($access['menus'] ?? []) as $menu) {
            if (! is_array($menu) || ! ($menu['can_view'] ?? false)
                || (string) ($menu['permission_view'] ?? '') !== 'user_management.view') {
                continue;
            }
            if ($permission === 'user_management.view') {
                return $next($request);
            }
            if (($menu['can_edit'] ?? false)
                && (string) ($menu['permission_update'] ?? '') === 'user_management.edit') {
                return $next($request);
            }
        }

        throw UnauthorizedException::forPermissions([$permission]);
    }
}
