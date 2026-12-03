<?php

namespace App\Services\Cogs\V10;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Matrix is canonical. A Spatie grant or legacy warehouse portal alone cannot bypass COGS scope. */
class RecipeMatrixGate
{
    public function assert(Request $request, string $action): void
    {
        $user = $request->user();
        if (! $user || ! in_array($action, ['view', 'create', 'edit', 'delete'], true)) {
            throw new AccessDeniedHttpException('Recipe access denied.');
        }
        $assignment = DB::table('user_access_assignments')->where('user_id', $user->id)->first();
        $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
        $menu = DB::table('access_menus')->where('code', 'erp-v10-cogs-recipes')->where('is_active', true)->first();
        if (! $assignment || ! $portal || ! $menu || (string) $menu->portal_id !== (string) $portal->id) {
            throw new AccessDeniedHttpException('COGS Recipe is not assigned to this account.');
        }
        $role = (string) $assignment->access_role_id;
        $level = $assignment->access_level_id ? (string) $assignment->access_level_id : null;
        $portalGrant = $this->effective('access_role_portal_permissions', 'portal_id', (string) $portal->id, $role, $level);
        $menuGrant = $this->effective('access_role_menu_permissions', 'menu_id', (string) $menu->id, $role, $level);
        if (! (bool) ($portalGrant->can_view ?? false) ||
            ! (bool) ($menuGrant->can_view ?? false) ||
            ! (bool) ($menuGrant->{'can_'.$action} ?? false)) {
            throw new AccessDeniedHttpException('COGS Recipe Access Matrix denies this action.');
        }
    }

    private function effective(string $table, string $column, string $resourceId, string $role, ?string $level): ?object
    {
        $query = DB::table($table)->where('access_role_id', $role)->where($column, $resourceId);
        if ($level !== null) {
            $specific = (clone $query)->where('access_level_id', $level)->first();
            if ($specific) {
                return $specific; // Exact level deny overrides role-wide grant.
            }
        }
        return $query->whereNull('access_level_id')->first();
    }
}
