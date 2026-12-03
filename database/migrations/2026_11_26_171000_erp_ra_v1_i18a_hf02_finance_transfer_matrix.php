<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * I18A-HF02: expose transfer entitlement under User Management > Finance Matrix.
 * No access_role_* or Spatie grants are created, edited or deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions',
            'access_role_portal_permissions', 'access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException("I18A-HF02: missing prerequisite {$table}");
            }
        }

        DB::transaction(static function (): void {
            $finance = DB::table('access_portals')->where('code', 'finance')
                ->where('is_active', true)->lockForUpdate()->first(['id']);
            if ($finance === null) {
                throw new RuntimeException('I18A-HF02: Finance portal absent/inactive; no changes.');
            }
            $oldMenu = DB::table('access_menus')->where('code', 'pur-v2-finance-transfer-release')->first();
            if ($oldMenu === null || !(bool) $oldMenu->is_active
                || (string) $oldMenu->permission_view !== 'purchasing_v2.finance.release.view'
                || (string) $oldMenu->permission_update !== 'purchasing_v2.finance.release.process') {
                throw new RuntimeException('I18A-HF02: I08 source entitlement missing/changed; apply I08 migration first.');
            }

            $now = now();
            foreach (['purchasing_v2.finance.release.view', 'purchasing_v2.finance.release.process'] as $permission) {
                if (!DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert([
                        'name' => $permission, 'guard_name' => 'web',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            $code = 'finance-po-advance-transfer';
            $found = DB::table('access_menus')->where('code', $code)->lockForUpdate()->first();
            if ($found !== null) {
                if ((string) $found->portal_id !== (string) $finance->id
                    || !(bool) $found->is_active
                    || (string) $found->permission_view !== 'purchasing_v2.finance.release.view'
                    || (string) $found->permission_update !== 'purchasing_v2.finance.release.process'
                    || $found->permission_create !== null || $found->permission_delete !== null) {
                    throw new RuntimeException('I18A-HF02: Finance menu collision/drift; do not overwrite.');
                }
                return; // Existing matching menu is already registered.
            }

            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(),
                'portal_id' => (string) $finance->id,
                'code' => $code,
                'name' => 'Transfer Dana PO / ADVANCE',
                'path' => '/purchasing/order-management?tab=purchase-order',
                'sort_order' => 315,
                'permission_view' => 'purchasing_v2.finance.release.view',
                'permission_create' => null,
                'permission_update' => 'purchasing_v2.finance.release.process',
                'permission_delete' => null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Intentionally non-destructive. Roles and grants need an explicit review.
    }
};
