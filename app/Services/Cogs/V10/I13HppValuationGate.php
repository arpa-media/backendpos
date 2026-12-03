<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** New Finance HPP permission, independent of COGS and I12 menu grants. */
final class I13HppValuationGate
{
    public function __construct(private readonly I08VarianceGate $scope) {}

    public function assert(Request $request): void
    {
        if (!$request->user()) throw new AccessDeniedHttpException('Unauthenticated.');
        $assignment = DB::table('user_access_assignments')->where('user_id', $request->user()->id)->first();
        $portal = DB::table('access_portals')->where('code', 'hpp')->where('is_active', true)->first();
        $menu = DB::table('access_menus')->where('code', 'erp-v10-hpp-stock-valuation')->where('is_active', true)->first();
        if (!$assignment || !$portal || !$menu || (string) $menu->portal_id !== (string) $portal->id) {
            throw new AccessDeniedHttpException('HPP Stock Valuation not assigned.');
        }
        foreach ([['access_role_portal_permissions', 'portal_id', (string) $portal->id],
                  ['access_role_menu_permissions', 'menu_id', (string) $menu->id]] as [$table, $column, $resource]) {
            $query = DB::table($table)->where('access_role_id', (string) $assignment->access_role_id)->where($column, $resource);
            $level = $assignment->access_level_id ? (string) $assignment->access_level_id : null;
            $grant = $level !== null ? (clone $query)->where('access_level_id', $level)->first() : null;
            $grant ??= $query->whereNull('access_level_id')->first();
            if (!(bool) ($grant->can_view ?? false)) throw new AccessDeniedHttpException('Blocked by Finance HPP Access Matrix.');
        }
    }

    public function outlet(Request $request, string $id): string { return $this->scope->outlet($request, $id); }
    public function outletListScope(Request $request): ?string { return $this->scope->outletListScope($request); }
}
