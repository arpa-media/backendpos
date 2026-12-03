<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Explicit portal, role/level Access Matrix + outlet scope, never view by URL alone. */
final class I09AllocationGate
{
    public function __construct(private readonly I08VarianceGate $outletGate) {}

    public function assert(Request $request): void
    {
        if (! $request->user()) throw new AccessDeniedHttpException('Unauthenticated.');
        $assignment = DB::table('user_access_assignments')->where('user_id', $request->user()->id)->first();
        $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
        $menu = DB::table('access_menus')->where('code', 'erp-v10-cogs-hpp-allocation')->where('is_active', true)->first();
        if (! $assignment || ! $portal || ! $menu || (string) $menu->portal_id !== (string) $portal->id) {
            throw new AccessDeniedHttpException('I09 allocation menu not assigned.');
        }
        $role = (string) $assignment->access_role_id;
        $level = $assignment->access_level_id ? (string) $assignment->access_level_id : null;
        foreach ([['access_role_portal_permissions', 'portal_id', (string) $portal->id],
                  ['access_role_menu_permissions', 'menu_id', (string) $menu->id]] as [$table, $field, $resource]) {
            $base = DB::table($table)->where('access_role_id', $role)->where($field, $resource);
            $permission = $level !== null ? (clone $base)->where('access_level_id', $level)->first() : null;
            $permission ??= $base->whereNull('access_level_id')->first();
            if (! (bool) ($permission->can_view ?? false)) {
                throw new AccessDeniedHttpException('I09 allocation denied by role/level Access Matrix.');
            }
        }
    }
    public function outlet(Request $request, string $outlet): string { return $this->outletGate->outlet($request, $outlet); }
    public function listScope(Request $request): ?string { return $this->outletGate->outletListScope($request); }
}
