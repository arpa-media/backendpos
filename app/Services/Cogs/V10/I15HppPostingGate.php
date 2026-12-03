<?php

declare(strict_types=1);
namespace App\Services\Cogs\V10;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** New HPP gate, independent from I14 create and Operational COGS portal. */
final class I15HppPostingGate
{
    public function __construct(private readonly I14HppValueGate $scope) {}
    public function assert(Request $request,string $action='view'): void
    {
        $user=$request->user();
        if (!$user) throw new AccessDeniedHttpException('Unauthenticated');
        if (!in_array($action,['view','create','update'],true)) throw new AccessDeniedHttpException('Action not registered');
        $assignment=DB::table('user_access_assignments')->where('user_id',$user->id)->first();
        $portal=DB::table('access_portals')->where('code','hpp')->where('is_active',true)->first();
        $menu=DB::table('access_menus')->where('code','erp-v10-hpp-posting-gl')->where('is_active',true)->first();
        if (!$assignment || !$portal || !$menu || (string)$menu->portal_id!==(string)$portal->id)
            throw new AccessDeniedHttpException('I15 Access Matrix portal or menu missing');
        foreach ([['access_role_portal_permissions','portal_id',(string)$portal->id],
                  ['access_role_menu_permissions','menu_id',(string)$menu->id]] as [$table,$column,$resource]) {
            $base=DB::table($table)->where('access_role_id',(string)$assignment->access_role_id)->where($column,$resource);
            $level=$assignment->access_level_id?(string)$assignment->access_level_id:null;
            $grant=$level?(clone $base)->where('access_level_id',$level)->first():null;
            $grant ??= $base->whereNull('access_level_id')->first();
            if (!(bool)($grant->can_view??false) || ($column==='menu_id' && !(bool)($grant->{'can_'.$action}??false)))
                throw new AccessDeniedHttpException('I15 blocked by Access Matrix '.$action);
        }
    }
    public function outlet(Request $request,string $id): string { return $this->scope->outlet($request,$id); }
    public function outletListScope(Request $request): ?string { return $this->scope->outletListScope($request); }
}
