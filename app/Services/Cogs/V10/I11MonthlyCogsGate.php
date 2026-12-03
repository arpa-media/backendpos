<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class I11MonthlyCogsGate
{
    public function __construct(private readonly I08VarianceGate $scope) {}

    public function assert(Request $request, string $action = 'view'): void
    {
        if (! $request->user() || ! in_array($action, ['view', 'update'], true)) {
            throw new AccessDeniedHttpException('Monthly COGS access denied.');
        }
        $assignment = DB::table('user_access_assignments')->where('user_id', $request->user()->id)->first();
        $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
        $menu = DB::table('access_menus')->where('code', 'erp-v10-cogs-monthly-recap')->where('is_active', true)->first();
        if (! $assignment || ! $portal || ! $menu || (string) $menu->portal_id !== (string) $portal->id) {
            throw new AccessDeniedHttpException('Monthly COGS menu is not assigned.');
        }
        $role = (string) $assignment->access_role_id;
        $level = $assignment->access_level_id ? (string) $assignment->access_level_id : null;
        $required = [
            ['access_role_portal_permissions', 'portal_id', (string) $portal->id],
            ['access_role_menu_permissions', 'menu_id', (string) $menu->id],
        ];
        foreach ($required as [$table, $column, $resource]) {
            $base = DB::table($table)->where('access_role_id', $role)->where($column, $resource);
            $grant = $level !== null ? (clone $base)->where('access_level_id', $level)->first() : null;
            $grant ??= $base->whereNull('access_level_id')->first();
            if (! (bool) ($grant->can_view ?? false)) {
                throw new AccessDeniedHttpException('Monthly COGS denied by Access Matrix.');
            }
            if ($table === 'access_role_menu_permissions' && $action === 'update'
                && ! (bool) ($grant->can_update ?? false)) {
                throw new AccessDeniedHttpException('Monthly COGS classification update not granted.');
            }
        }
    }

    public function outlet(Request $request, string $outletId): string
    {
        return $this->scope->outlet($request, $outletId);
    }

    public function outletListScope(Request $request): ?string
    {
        return $this->scope->outletListScope($request);
    }
}
