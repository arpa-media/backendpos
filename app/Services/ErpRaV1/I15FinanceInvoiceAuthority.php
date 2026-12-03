<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Models\User;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};

/** Source of access: Bank menu Access Matrix AND Spatie web. No user bypass. */
final class I15FinanceInvoiceAuthority
{
    public function scope(Request $request, string $company, ?string $outlet = null,
        bool $document = false): array
    {
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $ids = array_values(array_filter(array_map('strval', $scope['outlet_ids'] ?? [])));
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && !OutletScope::isLocked($request);
        if ($outlet !== null && $outlet !== '' && !$corporate && !in_array($outlet, $ids, true)) {
            throw new AuthorizationException('Outlet di luar scope Finance user.');
        }
        if ($document && ($outlet === null || $outlet === '') && !$corporate) {
            throw new AuthorizationException('Invoice corporate memerlukan akses PT/corporate.');
        }
        if (!$corporate && (!$ids || !DB::table('finance_outlet_company_mappings')
            ->where('company_code', $company)->where('is_active', true)
            ->whereIn('outlet_id', $ids)->exists())) {
            throw new AuthorizationException('PT di luar scope Finance user.');
        }
        return ['outlet_ids' => $ids, 'corporate' => $corporate];
    }

    public function actor(Request $request, string $direction, string $action): User
    {
        if (!in_array($direction, ['INCOMING', 'OUTGOING'], true)
            || !in_array($action, ['view', 'create', 'update', 'issue', 'settle'], true)) {
            throw new AuthorizationException('Jenis invoice atau aksi tidak diizinkan.');
        }
        $actor = $request->user();
        $prefix = 'finance.invoice.'.strtolower($direction).'.';
        // Issue and treasury-link are Matrix Edit actions; no hidden extra permission.
        $permissionAction = in_array($action, ['issue', 'settle'], true) ? 'update' : $action;
        $token = strtolower((string) ($actor?->currentAccessToken()?->name ?? ''));
        if (!$actor instanceof User || !(bool) $actor->is_active || $token === 'pos'
            || str_starts_with($token, 'pos:')
            || !$actor->hasPermissionTo($prefix.$permissionAction, 'web')) {
            throw new AuthorizationException('Permission Finance Invoice belum diberikan.');
        }
        foreach (['access_portals', 'access_menus', 'user_access_assignments',
            'access_role_menu_permissions', 'access_role_portal_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new AuthorizationException('Access Matrix belum tersedia.');
        }
        $assignments = DB::table('user_access_assignments')->where('user_id', $actor->getKey())
            ->limit(2)->get(['access_role_id', 'access_level_id']);
        if ($assignments->count() !== 1) throw new AuthorizationException('Access Matrix assignment tidak unik.');
        $assignment = $assignments->first();
        $portal = DB::table('access_portals')->where('code', 'bank')->where('is_active', true)->first(['id']);
        $menuCode = 'bank-i15-'.strtolower($direction).'-invoice';
        $menu = $portal ? DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', $menuCode)->where('is_active', true)->first() : null;
        if (!$menu || (string) $menu->permission_view !== $prefix.'view') {
            throw new AuthorizationException('Menu Invoice belum terdaftar pada Access Matrix.');
        }
        $role = (string) $assignment->access_role_id;
        $level = $assignment->access_level_id === null ? null : (string) $assignment->access_level_id;
        $pg = $this->grant('access_role_portal_permissions', 'portal_id', (string) $portal->id, $role, $level);
        $mg = $this->grant('access_role_menu_permissions', 'menu_id', (string) $menu->id, $role, $level);
        if (!$pg || !$pg->can_view || !$mg || !$mg->can_view
            || ($action === 'create' && !$mg->can_create)
            || (in_array($action, ['update', 'issue', 'settle'], true) && !$mg->can_edit)) {
            throw new AuthorizationException('Access Matrix menolak aksi Invoice.');
        }
        return $actor;
    }

    private function grant(string $table, string $field, string $id, string $role, ?string $level): ?object
    {
        $fields = $field === 'menu_id' ? ['access_level_id', 'can_view', 'can_edit', 'can_create']
            : ['access_level_id', 'can_view'];
        $rows = DB::table($table)->where('access_role_id', $role)->where($field, $id)
            ->where(static function ($q) use ($level): void {
                $q->whereNull('access_level_id');
                if ($level !== null) $q->orWhere('access_level_id', $level);
            })->limit(4)->get($fields);
        if ($rows->count() >= 4) return null;
        if ($level !== null) {
            $exact = $rows->filter(static fn ($r): bool => (string) ($r->access_level_id ?? '') === $level);
            if ($exact->count() > 1) return null;
            if ($exact->count() === 1) return $exact->first();
        }
        $generic = $rows->filter(static fn ($r): bool => $r->access_level_id === null);
        return $generic->count() === 1 ? $generic->first() : null;
    }
}
