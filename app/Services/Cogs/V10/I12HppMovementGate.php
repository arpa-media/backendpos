<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Finance HPP is independent of COGS portal. Enforce role/level matrix AND outlet scope. */
final class I12HppMovementGate
{
    public function __construct(private readonly I08VarianceGate $outletScope) {}

    public function assert(Request $request): void
    {
        if (! $request->user()) throw new AccessDeniedHttpException('Unauthenticated.');
        $assignment = DB::table('user_access_assignments')->where('user_id', $request->user()->id)->first();
        $portal = DB::table('access_portals')->where('code', 'hpp')->where('is_active', true)->first();
        $menu = DB::table('access_menus')->where('code', 'erp-v10-hpp-stock-movement')->where('is_active', true)->first();
        if (! $assignment || ! $portal || ! $menu || (string) $menu->portal_id !== (string) $portal->id) {
            throw new AccessDeniedHttpException('HPP Stock Movement not assigned.');
        }
        $role = (string) $assignment->access_role_id;
        $level = $assignment->access_level_id ? (string) $assignment->access_level_id : null;
        foreach ([['access_role_portal_permissions', 'portal_id', (string) $portal->id],
                  ['access_role_menu_permissions', 'menu_id', (string) $menu->id]] as [$table, $column, $resource]) {
            $query = DB::table($table)->where('access_role_id', $role)->where($column, $resource);
            $grant = $level !== null ? (clone $query)->where('access_level_id', $level)->first() : null;
            $grant ??= $query->whereNull('access_level_id')->first();
            if (! (bool) ($grant->can_view ?? false)) {
                throw new AccessDeniedHttpException('HPP Stock Movement blocked by Access Matrix.');
            }
        }
    }

    public function outlet(Request $request, string $id): string { return $this->outletScope->outlet($request, $id); }
    public function outletListScope(Request $request): ?string { return $this->outletScope->outletListScope($request); }
}
