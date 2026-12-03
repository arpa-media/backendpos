<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Console;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** FZ03: bounded role+level+Spatie+Matrix read; zero Control Center queries. */
final class Fz03ConsoleLauncherController extends Controller
{
    private const LINKS = [
        ['control-center','Control Center','/console/control-center','console-control-center','console.control_center.view','console'],
        ['system-health','System Health','/console/system-health','console-system-health','console.system_health.view','console'],
        ['file-management','File Management','/console/file-management','console-file-management','console.file_management.view','console'],
        ['maintenance','Maintenance','/console/maintenance','console-maintenance','console.maintenance.view','console'],
        ['user-management','User Management','/user-management','hr-user-management','user_management.view','human-resource'],
    ];

    public function __invoke(Request $request): JsonResponse
    {
        $deny = fn (): JsonResponse => response()->json(['data'=>['allowed'=>false,'links'=>[]]])
            ->header('Cache-Control','no-store, private');
        $user = $request->user();
        $token = strtolower((string) ($user?->currentAccessToken()?->name ?? ''));
        // ERP-FZ03-HF01:SPATIE-GUARD-COMPAT — verified ADMIN/DEFAULT can carry
        // the admin role on Sanctum while all menu action permissions remain web.
        // Accept either exact Spatie admin role; NEVER replace Matrix/Spatie checks.
        if (!$user || !(bool) $user->is_active || $token === 'pos' || str_starts_with($token,'pos:')
            || !($user->hasRole('admin','web') || $user->hasRole('admin','sanctum'))) return $deny();

        foreach (['user_access_assignments','access_roles','access_levels','access_portals',
            'access_menus','access_role_portal_permissions','access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) return $deny();
        }
        $assignments = DB::table('user_access_assignments as ua')
            ->join('access_roles as r','r.id','=','ua.access_role_id')
            ->leftJoin('access_levels as l','l.id','=','ua.access_level_id')
            ->where('ua.user_id',$user->getKey())->limit(2)
            ->get(['ua.access_role_id','ua.access_level_id','r.code as role_code',
                'r.is_active as role_active','l.code as level_code','l.is_active as level_active']);
        if ($assignments->count() !== 1) return $deny();
        $a = $assignments->first();
        if (strtoupper(trim((string) $a->role_code)) !== 'ADMIN'
            || strtoupper(trim((string) $a->level_code)) !== 'DEFAULT'
            || !(bool) $a->role_active || !(bool) $a->level_active) return $deny();

        $portals = DB::table('access_portals')->whereIn('code',['console','human-resource'])
            ->where('is_active',true)->get(['id','code'])->keyBy('code');
        $portalIds = $portals->pluck('id')->all();
        $menus = DB::table('access_menus')->whereIn('portal_id',$portalIds)
            ->whereIn('code',array_column(self::LINKS,3))->where('is_active',true)
            ->get(['id','portal_id','code','path','permission_view','permission_update'])->keyBy('code');
        $portalGrants = DB::table('access_role_portal_permissions')->where('access_role_id',$a->access_role_id)
            ->whereIn('portal_id',$portalIds)->where(function ($q) use ($a): void {
                $q->whereNull('access_level_id')->orWhere('access_level_id',$a->access_level_id);
            })->get(['portal_id','access_level_id','can_view']);
        $menuGrants = DB::table('access_role_menu_permissions')->where('access_role_id',$a->access_role_id)
            ->whereIn('menu_id',$menus->pluck('id')->all())->where(function ($q) use ($a): void {
                $q->whereNull('access_level_id')->orWhere('access_level_id',$a->access_level_id);
            })->get(['menu_id','access_level_id','can_view','can_edit']);

        $effective = function ($rows, string $column, string $id) use ($a): ?object {
            $candidate = $rows->filter(fn ($row) => (string) $row->{$column} === $id);
            $exact = $candidate->filter(fn ($row) => (string) ($row->access_level_id ?? '') === (string) $a->access_level_id);
            if ($exact->count() !== 1) {
                if ($exact->count() > 1) return null;
                $exact = $candidate->filter(fn ($row) => $row->access_level_id === null);
            }
            return $exact->count() === 1 ? $exact->first() : null;
        };

        $links = [];
        foreach (self::LINKS as [$key,$label,$path,$menuCode,$permission,$portalCode]) {
            $portal = $portals->get($portalCode);
            $menu = $menus->get($menuCode);
            if (!$portal || !$menu || (string) $menu->portal_id !== (string) $portal->id
                || (string) $menu->path !== $path || (string) $menu->permission_view !== $permission
                || !$user->hasPermissionTo($permission,'web')) continue;
            $p = $effective($portalGrants,'portal_id',(string) $portal->id);
            $m = $effective($menuGrants,'menu_id',(string) $menu->id);
            if (!$p || !(bool) $p->can_view || !$m || !(bool) $m->can_view) continue;
            // HR shortcut must actually permit management, not merely reading users.
            if ($key === 'user-management' && (!(bool) $m->can_edit
                || (string) $menu->permission_update !== 'user_management.edit'
                || !$user->hasPermissionTo('user_management.edit','web'))) continue;
            $links[] = ['key'=>$key,'label'=>$label,'path'=>$path];
        }
        $hasConsole = collect($links)->contains(fn ($link) => $link['key'] !== 'user-management');
        return response()->json(['data'=>['allowed'=>$hasConsole,'links'=>$hasConsole?$links:[]]])
            ->header('Cache-Control','no-store, private');
    }
}
