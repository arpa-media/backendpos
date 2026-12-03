<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Require explicit COGS portal + Ingredient menu role/level Matrix AND route Spatie/snapshot permission. */
final class IngredientMatrixGate
{
    public function assert(Request $request, string $action): void
    {
        if (! $request->user() || ! in_array($action, ['view', 'create', 'edit', 'delete'], true)) {
            throw new AccessDeniedHttpException('Ingredient permission denied.');
        }
        $assignment = DB::table('user_access_assignments')->where('user_id', $request->user()->id)->first();
        $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
        $menu = DB::table('access_menus')->where('code', 'erp-v10-cogs-ingredient')->where('is_active', true)->first();
        if (! $assignment || ! $portal || ! $menu || (string) $portal->id !== (string) $menu->portal_id) {
            throw new AccessDeniedHttpException('COGS Ingredient not assigned.');
        }
        $role = (string) $assignment->access_role_id;
        $level = $assignment->access_level_id ? (string) $assignment->access_level_id : null;
        $portalGrant = $this->effective('access_role_portal_permissions', 'portal_id', (string) $portal->id, $role, $level);
        $menuGrant = $this->effective('access_role_menu_permissions', 'menu_id', (string) $menu->id, $role, $level);
        if (! (bool) ($portalGrant->can_view ?? false) || ! (bool) ($menuGrant->can_view ?? false)
            || ! (bool) ($menuGrant->{'can_'.$action} ?? false)) {
            throw new AccessDeniedHttpException('COGS Ingredient role/level Access Matrix denied.');
        }
    }

    public function outlet(Request $request, ?string $outletId): string
    {
        $mode = OutletScope::mode($request);
        $scoped = OutletScope::id($request);
        if ($mode === 'NONE' || (! OutletScope::isAll($request) && ! $scoped) || (OutletScope::isLocked($request) && ! $scoped)) {
            throw new AccessDeniedHttpException('No authorized outlet scope.');
        }
        $chosen = $outletId ?: $scoped;
        if (! $chosen) {
            throw new AccessDeniedHttpException('Select an authorized outlet.');
        }
        if ($scoped && $chosen !== $scoped && ! OutletScope::isAll($request)) {
            throw new AccessDeniedHttpException('Outlet outside account scope.');
        }
        if (OutletScope::isLocked($request) && $chosen !== $scoped) {
            throw new AccessDeniedHttpException('Outlet scope locked.');
        }
        return $chosen;
    }

    private function effective(string $table, string $col, string $resource, string $role, ?string $level): ?object
    {
        $query = DB::table($table)->where('access_role_id', $role)->where($col, $resource);
        if ($level !== null) {
            $exact = (clone $query)->where('access_level_id', $level)->first();
            if ($exact) return $exact; // level deny wins over role-wide grant
        }
        return $query->whereNull('access_level_id')->first();
    }
}
