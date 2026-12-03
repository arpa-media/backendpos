<?php

declare(strict_types=1);
namespace App\Services\Cogs\V10;

use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Explicit portal + menu permission, in addition to Sanctum and Spatie. */
final class I07ItemSoldGate
{
    public function assertView(Request $request): void
    {
        if (! $request->user()) throw new AccessDeniedHttpException('Unauthenticated.');
        $assignment = DB::table('user_access_assignments')->where('user_id', $request->user()->id)->first();
        $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
        $menu = DB::table('access_menus')->where('code', 'erp-v10-cogs-item-sold')->where('is_active', true)->first();
        if (! $assignment || ! $portal || ! $menu || (string) $menu->portal_id !== (string) $portal->id) {
            throw new AccessDeniedHttpException('COGS Item Sold not assigned.');
        }
        $role = (string) $assignment->access_role_id;
        $level = $assignment->access_level_id ? (string) $assignment->access_level_id : null;
        $p = $this->permission('access_role_portal_permissions', 'portal_id', (string) $portal->id, $role, $level);
        $m = $this->permission('access_role_menu_permissions', 'menu_id', (string) $menu->id, $role, $level);
        if (! (bool) ($p->can_view ?? false) || ! (bool) ($m->can_view ?? false)) {
            throw new AccessDeniedHttpException('COGS Item Sold denied by role/level Access Matrix.');
        }
    }

    public function authorizedOutlets(Request $request, I07ItemSoldReadService $read): array
    {
        $scope = OutletScope::id($request);
        if (OutletScope::mode($request) === 'NONE' || (! OutletScope::isAll($request) && ! $scope)
            || (OutletScope::isLocked($request) && ! $scope)) {
            throw new AccessDeniedHttpException('No outlet scope.');
        }
        return $read->outlets(OutletScope::isAll($request) && ! OutletScope::isLocked($request) ? null : $scope);
    }

    public function outlet(Request $request, string $chosen, I07ItemSoldReadService $read): string
    {
        if (! in_array($chosen, array_column($this->authorizedOutlets($request, $read), 'id'), true)) {
            throw new AccessDeniedHttpException('Outlet outside authorized scope.');
        }
        return $chosen;
    }

    private function permission(string $table, string $col, string $id, string $role, ?string $level): ?object
    {
        $q = DB::table($table)->where('access_role_id', $role)->where($col, $id);
        if ($level !== null) {
            $exact = (clone $q)->where('access_level_id', $level)->first();
            if ($exact) return $exact;
        }
        return $q->whereNull('access_level_id')->first();
    }
}
