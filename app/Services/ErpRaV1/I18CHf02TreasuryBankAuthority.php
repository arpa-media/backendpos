<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Both Access Matrix (role/level) AND Spatie web, never inferred from login name. */
final class I18CHf02TreasuryBankAuthority
{
    public function actor(Request $request, string $action): User
    {
        if (!in_array($action, ['view', 'create', 'update', 'delete'], true)) {
            throw new AuthorizationException('Aksi Treasury Bank tidak dikenal.');
        }
        $actor = $request->user();
        $token = strtolower((string) ($actor?->currentAccessToken()?->name ?? ''));
        if (!$actor instanceof User || !(bool) $actor->is_active
            || $token === 'pos' || str_starts_with($token, 'pos:')
            || !$actor->hasPermissionTo('finance.treasury_bank.'.$action, 'web')) {
            throw new AuthorizationException('Hak Treasury Bank Spatie belum aktif.');
        }
        foreach (['access_portals', 'access_menus', 'user_access_assignments',
            'access_role_menu_permissions', 'access_role_portal_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new AuthorizationException('Access Matrix belum lengkap.');
        }
        $assignments = DB::table('user_access_assignments')->where('user_id', $actor->getKey())
            ->limit(2)->get(['access_role_id', 'access_level_id']);
        if ($assignments->count() !== 1) throw new AuthorizationException('Assignment Matrix tidak unik.');
        $assigned = $assignments->first();
        $portal = DB::table('access_portals')->where('code', 'finance')->where('is_active', true)->first(['id']);
        $menu = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'finance-treasury-bank-master')->where('is_active', true)
            ->where('permission_view', 'finance.treasury_bank.view')
            ->where('permission_create', 'finance.treasury_bank.create')
            ->where('permission_update', 'finance.treasury_bank.update')
            ->where('permission_delete', 'finance.treasury_bank.delete')->first(['id']) : null;
        if (!$menu) throw new AuthorizationException('Menu Treasury Bank belum terdaftar di Matrix.');
        $role = (string) $assigned->access_role_id;
        $level = $assigned->access_level_id === null ? null : (string) $assigned->access_level_id;
        $portalGrant = $this->grant('access_role_portal_permissions', 'portal_id',
            (string) $portal->id, $role, $level);
        $menuGrant = $this->grant('access_role_menu_permissions', 'menu_id',
            (string) $menu->id, $role, $level);
        $canView = $portalGrant && (bool) $portalGrant->can_view
            && $menuGrant && (bool) $menuGrant->can_view;
        $field = ['view' => 'can_view', 'create' => 'can_create',
            'update' => 'can_edit', 'delete' => 'can_delete'][$action];
        if (!$canView || !(bool) ($menuGrant->{$field} ?? false)) {
            throw new AuthorizationException('Access Matrix menolak aksi Treasury Bank.');
        }
        return $actor;
    }

    private function grant(string $table, string $key, string $id, string $role, ?string $level): ?object
    {
        $columns = $table === 'access_role_menu_permissions'
            ? ['access_level_id', 'can_view', 'can_create', 'can_edit', 'can_delete']
            : ['access_level_id', 'can_view'];
        $items = DB::table($table)->where('access_role_id', $role)->where($key, $id)
            ->where(static function ($q) use ($level): void {
                $q->whereNull('access_level_id');
                if ($level !== null) $q->orWhere('access_level_id', $level);
            })->limit(4)->get($columns);
        if ($items->count() >= 4) return null;
        if ($level !== null) {
            $exact = $items->filter(fn ($row) => (string) ($row->access_level_id ?? '') === $level);
            if ($exact->count() > 1) return null;
            if ($exact->count() === 1) return $exact->first();
        }
        $generic = $items->filter(fn ($row) => $row->access_level_id === null);
        return $generic->count() === 1 ? $generic->first() : null;
    }
}
