<?php

declare(strict_types=1);
namespace App\Services\Cogs\V10;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Require both Finance HPP portal and *this* menu. No borrowed COGS/I13 permissions. */
final class I14HppValueGate
{
    public function __construct(private readonly I08VarianceGate $outletScope) {}
    public function assert(Request $request, bool $prepare = false): void
    {
        $user = $request->user();
        if (!$user) throw new AccessDeniedHttpException('Unauthenticated');
        $assignment = DB::table('user_access_assignments')->where('user_id', $user->id)->first();
        $portal = DB::table('access_portals')->where('code','hpp')->where('is_active',true)->first();
        $menu = DB::table('access_menus')->where('code','erp-v10-hpp-value-preposting')->where('is_active',true)->first();
        if (!$assignment || !$portal || !$menu || (string) $portal->id !== (string) $menu->portal_id)
            throw new AccessDeniedHttpException('I14 menu/portal unassigned');
        foreach ([['access_role_portal_permissions','portal_id',(string)$portal->id],
                  ['access_role_menu_permissions','menu_id',(string)$menu->id]] as [$table,$column,$resource]) {
            $query = DB::table($table)->where('access_role_id',(string)$assignment->access_role_id)->where($column,$resource);
            $level = $assignment->access_level_id ? (string)$assignment->access_level_id : null;
            $grant = $level ? (clone $query)->where('access_level_id',$level)->first() : null;
            $grant ??= $query->whereNull('access_level_id')->first();
            if (!(bool)($grant->can_view ?? false) || ($prepare && !(bool)($grant->can_create ?? false)))
                throw new AccessDeniedHttpException('Blocked by I14 Access Matrix');
        }
    }
    public function outlet(Request $request,string $id): string { return $this->outletScope->outlet($request,$id); }
    public function outletListScope(Request $request): ?string { return $this->outletScope->outletListScope($request); }
}
