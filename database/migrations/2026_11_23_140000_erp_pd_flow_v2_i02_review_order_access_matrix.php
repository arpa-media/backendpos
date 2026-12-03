<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * ERP-PD-FLOW-V2-I02: additive, deny-by-default Review Order menu registration.
 * The existing Purchase Order and Realization permissions are not modified.
 * Administrator must explicitly grant Review Order via User Management Matrix.
 */
return new class extends Migration {
    private const MENU_CODE = 'purchasing-review-order';
    private const PATH = '/purchasing/review-order';
    private const VIEW = 'purchasing.review_order.view';

    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("ERP-PD-FLOW-V2-I02: {$table} missing; SAFE STOP.");
            }
        }

        DB::transaction(static function (): void {
            $portal = DB::table('access_portals')
                ->where('code', 'purchasing')->where('is_active', true)->first();
            if (! $portal) {
                throw new RuntimeException('ERP-PD-FLOW-V2-I02: active purchasing portal missing; SAFE STOP.');
            }

            $old = DB::table('access_menus')
                ->where('code', self::MENU_CODE)->lockForUpdate()->first();
            if ($old) {
                if ((string) $old->portal_id !== (string) $portal->id
                    || (string) $old->path !== self::PATH
                    || (string) $old->permission_view !== self::VIEW
                    || ! (bool) $old->is_active) {
                    throw new RuntimeException('ERP-PD-FLOW-V2-I02: Review Order menu collision; SAFE STOP.');
                }
            } else {
                // Never claim an existing route path belonging to another menu.
                if (DB::table('access_menus')->where('path', self::PATH)->exists()) {
                    throw new RuntimeException('ERP-PD-FLOW-V2-I02: Review Order path collision; SAFE STOP.');
                }

                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(),
                    'portal_id' => $portal->id,
                    'code' => self::MENU_CODE,
                    'name' => 'Review Order',
                    'path' => self::PATH,
                    'sort_order' => 36,
                    'permission_view' => self::VIEW,
                    'permission_create' => null,
                    'permission_update' => null,
                    'permission_delete' => null,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if (! DB::table('permissions')
                ->where('name', self::VIEW)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert([
                    'name' => self::VIEW,
                    'guard_name' => 'web',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // No access_role_menu_permissions, model_has_permissions or
            // role_has_permissions mutations: never overgrant review access.
        }, 3);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Intentionally non-destructive: Review Order may have received manual
        // Access Matrix grants. Disable it manually before any DB retirement.
    }
};
