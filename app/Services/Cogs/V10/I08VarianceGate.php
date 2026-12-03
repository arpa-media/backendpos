<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** COGS portal, stock variance menu role+level Access Matrix and outlet scoping. */
final class I08VarianceGate
{
    public function assert(Request $request, string $action): void
    {
        if (! $request->user() || ! in_array($action, ['view', 'create', 'delete'], true)) {
            throw new AccessDeniedHttpException('Stock Variance access denied.');
        }
        $assignment = DB::table('user_access_assignments')->where('user_id', $request->user()->id)->first();
        $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
        $menu = DB::table('access_menus')->where('code', 'erp-v10-cogs-stock-variance')->where('is_active', true)->first();
        if (! $assignment || ! $portal || ! $menu || (string) $menu->portal_id !== (string) $portal->id) {
            throw new AccessDeniedHttpException('Stock Variance menu not assigned.');
        }
        $role = (string) $assignment->access_role_id;
        $level = $assignment->access_level_id ? (string) $assignment->access_level_id : null;
        $portalGrant = $this->effective('access_role_portal_permissions', 'portal_id', (string) $portal->id, $role, $level);
        $menuGrant = $this->effective('access_role_menu_permissions', 'menu_id', (string) $menu->id, $role, $level);
        if (! (bool) ($portalGrant->can_view ?? false) || ! (bool) ($menuGrant->can_view ?? false)
            || ! (bool) ($menuGrant->{'can_'.$action} ?? false)) {
            throw new AccessDeniedHttpException('Stock Variance denied by role/level Access Matrix.');
        }
    }

    public function outlet(Request $request, string $id): string
    {
        $mode = OutletScope::mode($request);
        $scoped = OutletScope::id($request);
        if ($mode === 'NONE' || (! OutletScope::isAll($request) && ! $scoped)
            || (OutletScope::isLocked($request) && ! $scoped)
            || (OutletScope::isLocked($request) && $scoped !== $id)
            || ($scoped && ! OutletScope::isAll($request) && $scoped !== $id)) {
            throw new AccessDeniedHttpException('Outlet outside authorized scope.');
        }
        $exists = DB::table('outlets')->where('id', $id)->where('is_active', true)->exists();
        if (! $exists) throw new AccessDeniedHttpException('Outlet not active or not found.');
        return $id;
    }

    public function outletListScope(Request $request): ?string
    {
        if (OutletScope::mode($request) === 'NONE') throw new AccessDeniedHttpException('No outlet scope.');
        $scoped = OutletScope::id($request);
        if (OutletScope::isLocked($request) && ! $scoped) throw new AccessDeniedHttpException('Locked outlet not assigned.');
        if (! OutletScope::isAll($request) && ! $scoped) throw new AccessDeniedHttpException('No outlet scope.');
        return OutletScope::isAll($request) && ! OutletScope::isLocked($request) ? null : $scoped;
    }

    private function effective(string $table, string $column, string $resource, string $role, ?string $level): ?object
    {
        $query = DB::table($table)->where('access_role_id', $role)->where($column, $resource);
        if ($level !== null) {
            $exact = (clone $query)->where('access_level_id', $level)->first();
            if ($exact) return $exact;
        }
        return $query->whereNull('access_level_id')->first();
    }
}
