<?php

declare(strict_types=1);

namespace App\Support\ErpRaV1;

use App\Support\{BackofficeOutletScope, FinanceOutletFilter, OutletScope};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};

/** Finance corporate scope, Access Matrix and Spatie must all authorize each action. */
final class I17ReaderAuthority
{
    public function authorize(Request $request, string $company, string $action): array
    {
        if (!in_array($company, ['BKJB', 'MDMF'], true)
            || !in_array($action, ['view', 'prepare', 'activate'], true)) {
            throw new AuthorizationException('Scope atau tindakan tidak diperkenankan.');
        }
        $user = $request->user();
        $token = strtolower((string) ($user?->currentAccessToken()?->name ?? ''));
        if (!$user || !(bool) $user->is_active || $token === 'pos'
            || str_starts_with($token, 'pos:')) {
            throw new AuthorizationException('Hanya Backoffice Finance yang diperkenankan.');
        }
        foreach (['access_portals', 'access_menus', 'user_access_assignments',
            'access_role_menu_permissions', 'access_role_portal_permissions',
            'finance_outlet_company_mappings'] as $table) {
            if (!Schema::hasTable($table)) throw new AuthorizationException('Access Matrix belum siap.');
        }
        foreach (array_unique(['view', $action]) as $permission) {
            if (!$user->hasPermissionTo('finance.reader_cutover.'.$permission, 'web')) {
                throw new AuthorizationException('Izin Spatie Finance belum diberikan.');
            }
        }
        $portal = DB::table('access_portals')->where('code', 'finance')
            ->where('is_active', true)->first(['id']);
        $menu = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'finance-i17-reader-cutover')->where('is_active', true)->first() : null;
        if (!$menu || (string) $menu->permission_view !== 'finance.reader_cutover.view'
            || (string) $menu->permission_create !== 'finance.reader_cutover.prepare'
            || (string) $menu->permission_update !== 'finance.reader_cutover.activate') {
            throw new AuthorizationException('Menu Finance tidak valid di Access Matrix.');
        }
        $assignment = DB::table('user_access_assignments')->where('user_id', $user->getKey())
            ->limit(2)->get(['access_role_id', 'access_level_id']);
        if ($assignment->count() !== 1) throw new AuthorizationException('Role Matrix harus tunggal.');
        $role = (string) $assignment->first()->access_role_id;
        $level = $assignment->first()->access_level_id === null ? null
            : (string) $assignment->first()->access_level_id;
        foreach ([['access_role_portal_permissions', 'portal_id', (string) $portal->id],
            ['access_role_menu_permissions', 'menu_id', (string) $menu->id]] as [$table, $column, $id]) {
            $rows = DB::table($table)->where('access_role_id', $role)->where($column, $id)
                ->where(static function ($query) use ($level): void {
                    $query->whereNull('access_level_id');
                    if ($level !== null) $query->orWhere('access_level_id', $level);
                })->limit(3)->get(['access_level_id', 'can_view',
                    ...($table === 'access_role_menu_permissions' ? ['can_create', 'can_edit'] : [])]);
            if ($rows->count() > 2) throw new AuthorizationException('Matrix memiliki izin ambigu.');
            $exact = $level === null ? collect() : $rows->filter(static fn ($r) => (string) ($r->access_level_id ?? '') === $level);
            $generic = $rows->filter(static fn ($r) => $r->access_level_id === null);
            $record = $exact->count() === 1 ? $exact->first()
                : ($exact->isEmpty() && $generic->count() === 1 ? $generic->first() : null);
            if (!$record || !(bool) $record->can_view) throw new AuthorizationException('Matrix menolak akses Finance.');
            if ($table === 'access_role_menu_permissions') {
                $field = $action === 'prepare' ? 'can_create' : ($action === 'activate' ? 'can_edit' : 'can_view');
                if (!(bool) $record->{$field}) throw new AuthorizationException('Matrix menolak tindakan Finance.');
            }
        }
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $allowed = array_values(array_unique(array_map('strval', $scope['outlet_ids'] ?? [])));
        if (!(bool) $request->attributes->get('outlet_scope_can_adjust', false)
            || OutletScope::isLocked($request)) {
            throw new AuthorizationException('Hanya scope corporate Finance yang boleh mengelola reader PT.');
        }
        $all = DB::table('finance_outlet_company_mappings')->where('company_code', $company)
            ->where('is_active', true)->distinct()->pluck('outlet_id')
            ->map(static fn ($v): string => (string) $v)->all();
        if (array_diff($all, $allowed)) {
            throw new AuthorizationException('Akses outlet PT tidak lengkap.');
        }
        return ['user_id' => (string) $user->getKey(), 'role_id' => $role,
            'outlet_ids' => $all, 'corporate' => true];
    }
}
