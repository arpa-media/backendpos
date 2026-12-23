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
            'user_management.view', 'user_management.edit', \App\Support\ErpFixBugV1I02MatrixAccess::PERMISSION,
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
        $delegated = $permission === \App\Support\ErpFixBugV1I02MatrixAccess::PERMISSION;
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

        if ($delegated && \App\Support\ErpFixBugV1I02MatrixAccess::canEdit($access['menus'] ?? [])) {
            $this->assertDelegatedTarget($request, (string) $assignment->access_role_id, $permission);
            return $next($request);
        }
        throw UnauthorizedException::forPermissions([$permission]);
    }

    private function assertDelegatedTarget(Request $request, string $actorRole, string $permission): void
    {
        // General UM editors keep their existing authority. Delegated editors
        // cannot edit their own role, ADMIN/HR, or a role with management grants.
        $id = $request->input('access_role_id');
        if (! is_string($id) || $id === '') throw UnauthorizedException::forPermissions([$permission]);
        $role = \App\Models\AccessRole::query()->find($id);
        $protected = \App\Models\AccessMenu::query()->get()->filter(fn ($menu) =>
            \App\Support\ErpFixBugV1I02MatrixAccess::protectedMenu($menu->toArray()));
        $managementIds = $protected->pluck('id')->all();
        $hasGrant = \App\Models\AccessRoleMenuPermission::query()->where('access_role_id', $id)
            ->whereIn('menu_id', $managementIds)->where(function ($q) {
                $q->where('can_create', true)->orWhere('can_edit', true)->orWhere('can_delete', true);
            })->exists();
        if (! $role || (string) $role->id !== $id || ! $role->is_active || \App\Support\ErpFixBugV1I02MatrixAccess::protectedRole((string) $role->code, $id, $actorRole, $hasGrant)) {
            throw UnauthorizedException::forPermissions([$permission]);
        }
        // A single or bulk menu request must not alter management authority.
        // Portal changes cannot activate dormant management grants because
        // all roles having any such action grant (even at another level) are protected.
        if ($request->is('*/menu-permissions', '*/menu-permissions/bulk')) {
            $rows = $request->is('*/bulk') ? $request->input('rows') : [$request->all()];
            if (! is_array($rows) || ! count($rows)) throw UnauthorizedException::forPermissions([$permission]);
            $ids = [];
            foreach ($rows as $row) {
                if (! is_array($row) || ! is_string($row['menu_id'] ?? null)) throw UnauthorizedException::forPermissions([$permission]);
                $ids[] = $row['menu_id'];
            }
            // Require exact canonical IDs, not case/accent-insensitive SQL aliases.
            $canonical = \App\Models\AccessMenu::query()->whereIn('id', $ids)->pluck('id')->map('strval')->all();
            if (array_diff($ids, $canonical) || array_intersect($ids, $managementIds)) throw UnauthorizedException::forPermissions([$permission]);
        } elseif (! $request->is('*/portal-permissions', '*/portal-permissions/bulk')) {
            throw UnauthorizedException::forPermissions([$permission]);
        }
    }
}

