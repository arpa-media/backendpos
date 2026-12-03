<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\User;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lightweight, deny-by-default launcher admission via CURRENT Access Matrix.
 * This is not an approval or PT membership policy: company/outlet data scope
 * and financial actions have independent server-side guards.
 * Exact level rows override role-level defaults, including explicit DENY.
 */
final class FundRequestV2LauncherPermissionService
{
    private const TABLES = [
        'user_access_assignments', 'access_roles', 'access_levels',
        'access_portals', 'access_menus',
        'access_role_portal_permissions', 'access_role_menu_permissions',
    ];

    /** @return array{can_view:bool,can_create:bool} */
    public function capabilities(User $actor, string $chamber): array
    {
        $denied = ['can_view' => false, 'can_create' => false];
        if (!(bool) $actor->is_active || !isset(Catalog::CHAMBERS[$chamber])) {
            return $denied;
        }
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table)) return $denied;
        }
        $assignments = DB::table('user_access_assignments as ua')
            ->join('access_roles as ar', 'ar.id', '=', 'ua.access_role_id')
            ->leftJoin('access_levels as al', 'al.id', '=', 'ua.access_level_id')
            ->where('ua.user_id', $actor->getKey())->limit(2)
            ->get(['ua.access_role_id', 'ua.access_level_id',
                'ar.is_active as role_active', 'al.is_active as level_active']);
        if ($assignments->count() !== 1) return $denied;
        $assignment = $assignments->first();
        if (!(bool) $assignment->role_active
            || ($assignment->access_level_id !== null && !(bool) $assignment->level_active)) {
            return $denied;
        }

        $portal = DB::table('access_portals')
            ->where('code', Catalog::PORTAL_CODE)->where('is_active', true)->first(['id']);
        if (!$portal) return $denied;
        $menuCode = 'pur-v2-request-' . Catalog::CHAMBERS[$chamber]['slug'];
        $menu = DB::table('access_menus')
            ->where('portal_id', $portal->id)->where('code', $menuCode)
            ->where('is_active', true)->first(['id']);
        if (!$menu) return $denied;

        $roleId = $assignment->access_role_id;
        $levelId = $assignment->access_level_id;
        $portalRows = DB::table('access_role_portal_permissions')
            ->where('access_role_id', $roleId)->where('portal_id', $portal->id)
            ->where(function ($query) use ($levelId): void {
                $query->whereNull('access_level_id');
                if ($levelId !== null) $query->orWhere('access_level_id', $levelId);
            })->get(['access_level_id', 'can_view']);
        $portalGrant = self::chooseLevelRow($portalRows->all(), $levelId);
        if (!$portalGrant || !(bool) $portalGrant->can_view) return $denied;

        $menuRows = DB::table('access_role_menu_permissions')
            ->where('access_role_id', $roleId)->where('menu_id', $menu->id)
            ->where(function ($query) use ($levelId): void {
                $query->whereNull('access_level_id');
                if ($levelId !== null) $query->orWhere('access_level_id', $levelId);
            })->get(['access_level_id', 'can_view', 'can_create']);
        $menuGrant = self::chooseLevelRow($menuRows->all(), $levelId);
        $view = $menuGrant !== null && (bool) $menuGrant->can_view;
        return [
            'can_view' => $view,
            'can_create' => $view && (bool) $menuGrant->can_create,
        ];
    }

    public function assertCanView(User $actor, string $chamber): void
    {
        if (!$this->capabilities($actor, $chamber)['can_view']) {
            throw new AuthorizationException('Akses menu Pengajuan Dana belum diberikan pada Access Matrix.');
        }
    }

    public function assertCanCreate(User $actor, string $chamber): void
    {
        if (!$this->capabilities($actor, $chamber)['can_create']) {
            throw new AuthorizationException('Akses Create Pengajuan Dana belum diberikan pada Access Matrix.');
        }
    }

    /** @param array<int,object> $rows */
    private static function chooseLevelRow(array $rows, mixed $levelId): ?object
    {
        if ($levelId !== null) {
            $exact = array_values(array_filter($rows, static fn ($row): bool =>
                (string) ($row->access_level_id ?? '') === (string) $levelId));
            if (count($exact) > 1) return null;
            if (count($exact) === 1) return $exact[0];
        }
        $base = array_values(array_filter($rows, static fn ($row): bool =>
            ($row->access_level_id ?? null) === null));
        return count($base) === 1 ? $base[0] : null;
    }
}
