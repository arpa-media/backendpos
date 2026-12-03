<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    // Preserve active View menus. Remove only fictitious menu actions which
    // have no route, and map the two real Warehouse write actions correctly.
    private const CONTRACT = [
        'warehouse-report-executive' => [
            'permission_create' => ['warehouse.report.executive.run', null],
            'permission_update' => ['warehouse.report.executive.resolve', null],
            'clear' => ['can_create', 'can_edit', 'can_delete'],
        ],
        'warehouse-report-operations' => [
            'permission_create' => ['warehouse.report.operations.run', null],
            'permission_update' => ['warehouse.report.operations.resolve', null],
            'clear' => ['can_create', 'can_edit', 'can_delete'],
        ],
        'warehouse-report-finance' => [
            'permission_create' => ['warehouse.report.finance.run', null],
            'permission_update' => ['warehouse.report.finance.resolve', null],
            'clear' => ['can_create', 'can_edit', 'can_delete'],
        ],
        'warehouse-report-audit' => [
            'permission_create' => ['warehouse.report.audit.run', null],
            'permission_update' => ['warehouse.report.audit.resolve', null],
            'clear' => ['can_create', 'can_edit', 'can_delete'],
        ],
        'warehouse-hardening-go-live' => [
            'permission_update' => ['warehouse.control.go_live.approve', 'warehouse.control.go_live.waive'],
            'clear' => ['can_edit'],
        ],
        'warehouse-hardening-reversal' => [
            'permission_create' => ['warehouse.control.reversal.run', 'warehouse.control.reversal.create'],
            'clear' => ['can_create'],
        ],
    ];

    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'access_role_menu_permissions', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('S06-HF02 membutuhkan tabel '.$table.'.');
            }
        }
        DB::transaction(function (): void {
            $portalId = DB::table('access_portals')->where('code', 'warehouse-operations')->value('id');
            if (! $portalId) throw new RuntimeException('Portal Housemade belum ada.');

            // Validate ALL contracts before the first catalog write.
            $plan = [];
            $oldNames = [];
            foreach (self::CONTRACT as $code => $spec) {
                $menu = DB::table('access_menus')->where('code', $code)->lockForUpdate()->first();
                if (! $menu || (string) $menu->portal_id !== (string) $portalId) {
                    throw new RuntimeException('Menu Warehouse tidak dikenal: '.$code);
                }
                $changes = [];
                foreach (['permission_create', 'permission_update'] as $column) {
                    if (! isset($spec[$column])) continue;
                    [$old, $new] = $spec[$column];
                    $oldNames[] = $old;
                    $current = (string) ($menu->{$column} ?? '');
                    if ($current !== (string) $old && $current !== (string) ($new ?? '')) {
                        throw new RuntimeException('Mapping permission telah berubah; review: '.$code.'.'.$column);
                    }
                    if ($current === (string) $old) $changes[$column] = $new;
                }
                $plan[] = ['menu' => $menu, 'spec' => $spec, 'changes' => $changes];
            }
            $oldNames = array_values(array_unique($oldNames));
            $otherReferences = DB::table('access_menus')
                ->whereNotIn('code', array_keys(self::CONTRACT))
                ->where(function ($query) use ($oldNames): void {
                    foreach (['permission_view', 'permission_create', 'permission_update', 'permission_delete'] as $column) {
                        $query->orWhereIn($column, $oldNames);
                    }
                })->exists();
            if ($otherReferences) {
                throw new RuntimeException('Ada menu lain masih menggunakan permission lama; review manual diperlukan.');
            }

            foreach ($plan as $item) {
                if ($item['changes'] === []) continue;
                $menu = $item['menu'];
                DB::table('access_menus')->where('id', $menu->id)
                    ->update($item['changes'] + ['updated_at' => now()]);
                // New real action names must not inherit a previously enabled
                // checkbox for an unrelated, unregistered permission.
                $reset = array_fill_keys($item['spec']['clear'], false);
                DB::table('access_role_menu_permissions')->where('menu_id', $menu->id)
                    ->update($reset + ['updated_at' => now()]);
            }
            // Register only REAL existing API actions, no automatic role grants.
            Permission::findOrCreate('warehouse.control.go_live.waive', 'web');
            Permission::findOrCreate('warehouse.control.reversal.create', 'web');
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Historical Matrix edits are deliberate; never restore fictitious
        // permissions or silently re-grant access during rollback.
    }
};
