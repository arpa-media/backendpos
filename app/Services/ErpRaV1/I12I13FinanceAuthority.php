<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};

/** Existing Finance Chart of Account Access Matrix AND Spatie web; no grants. */
final class I12I13FinanceAuthority
{
    public function actor(Request $request, bool $update): User
    {
        $actor = $request->user();
        $permission = $update ? 'finance.coa.update' : 'finance.coa.view';
        $token = strtolower((string) ($actor?->currentAccessToken()?->name ?? ''));
        if (!$actor instanceof User || !(bool) $actor->is_active
            || $token === 'pos' || str_starts_with($token, 'pos:')
            || !$actor->hasPermissionTo($permission, 'web')) {
            throw new AuthorizationException('Akses Master CoA Finance tidak diizinkan.');
        }
        foreach (['access_portals', 'access_menus', 'user_access_assignments',
            'access_role_menu_permissions', 'access_role_portal_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new AuthorizationException('Access Matrix belum tersedia.');
        }
        $assignments = DB::table('user_access_assignments')->where('user_id', $actor->getKey())
            ->limit(2)->get(['access_role_id', 'access_level_id']);
        if ($assignments->count() !== 1) throw new AuthorizationException('Access Matrix belum memiliki satu penugasan aktif.');
        $assigned = $assignments->first();
        $portal = DB::table('access_portals')->where('code', 'finance')->where('is_active', true)->first(['id']);
        $menu = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'finance-chart-of-accounts')->where('is_active', true)
            ->where('permission_view', 'finance.coa.view')
            ->where('permission_update', 'finance.coa.update')->first(['id']) : null;
        if (!$portal || !$menu) throw new AuthorizationException('Master CoA Finance belum terdaftar.');
        $role = (string) $assigned->access_role_id;
        $level = $assigned->access_level_id === null ? null : (string) $assigned->access_level_id;
        $portalGrant = $this->grant('access_role_portal_permissions', 'portal_id', (string) $portal->id, $role, $level);
        $menuGrant = $this->grant('access_role_menu_permissions', 'menu_id', (string) $menu->id, $role, $level);
        if (!$portalGrant || !(bool) $portalGrant->can_view || !$menuGrant
            || !(bool) $menuGrant->can_view || ($update && !(bool) $menuGrant->can_edit)) {
            throw new AuthorizationException('Access Matrix menolak akses CoA Finance.');
        }
        return $actor;
    }

    private function grant(string $table, string $foreign, string $resource, string $role, ?string $level): ?object
    {
        $columns = $table === 'access_role_menu_permissions'
            ? ['access_level_id', 'can_view', 'can_edit'] : ['access_level_id', 'can_view'];
        $rows = DB::table($table)->where('access_role_id', $role)->where($foreign, $resource)
            ->where(static function ($query) use ($level): void {
                $query->whereNull('access_level_id');
                if ($level !== null) $query->orWhere('access_level_id', $level);
            })->limit(4)->get($columns);
        if ($rows->count() >= 4) return null;
        if ($level !== null) {
            $exact = $rows->filter(static fn ($row): bool => (string) ($row->access_level_id ?? '') === $level);
            if ($exact->count() > 1) return null;
            if ($exact->count() === 1) return $exact->first();
        }
        $base = $rows->filter(static fn ($row): bool => $row->access_level_id === null);
        return $base->count() === 1 ? $base->first() : null;
    }
}
