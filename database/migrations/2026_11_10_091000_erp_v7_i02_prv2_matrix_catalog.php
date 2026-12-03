<?php

declare(strict_types=1);

use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * ERP V7 I02 expand-only catalog, NO role/level grants and NO route rewiring.
 * Never changes approval states, historic tasks, PRv2 data or legacy PR data.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions', 'access_roles',
            'access_levels', 'access_role_portal_permissions', 'access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException('ERP V7 I02 prerequisite table missing: ' . $table);
            }
        }
        DB::transaction(static function (): void {
            $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
                ->where('is_active', true)->first(['id']);
            if (!$portal) {
                throw new RuntimeException('ERP V7 I02 needs the active PRv2 portal; run prior migrations first.');
            }
            $portalId = (string) $portal->id;

            // Validate preexisting request catalog; no repair by overwriting grants.
            foreach (Catalog::chamberEntitlements() as $entry) {
                $existingRequest = DB::table('access_menus')
                    ->where('code', $entry['request_menu'])->first();
                if (!$existingRequest || (string) $existingRequest->portal_id !== $portalId
                    || (string) $existingRequest->permission_view !== $entry['request_view']
                    || (string) $existingRequest->permission_create !== $entry['request_create']) {
                    throw new RuntimeException('ERP V7 I02 request catalog precondition failed: ' . $entry['request_menu']);
                }
            }

            // Pre-validate every row before mutating anything; operator edits
            // to name/path/sort_order and role grants are preserved on reapply.
            foreach (Catalog::newMenus() as $definition) {
                $existing = DB::table('access_menus')->where('code', $definition['code'])->first();
                if (!$existing) continue;
                if ((string) $existing->portal_id !== $portalId) {
                    throw new RuntimeException('ERP V7 I02 menu collision (portal): ' . $definition['code']);
                }
                foreach (['permission_view', 'permission_create', 'permission_update', 'permission_delete'] as $field) {
                    if (($existing->{$field} ?? null) !== $definition[$field]) {
                        throw new RuntimeException('ERP V7 I02 menu collision (permission): ' . $definition['code'] . '.' . $field);
                    }
                }
            }

            $now = now();
            foreach (Catalog::newPermissions() as $name) {
                if (!DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert([
                        'name' => $name, 'guard_name' => 'web',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
            foreach (Catalog::newMenus() as $definition) {
                if (DB::table('access_menus')->where('code', $definition['code'])->exists()) continue;
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(), 'portal_id' => $portalId,
                    'code' => $definition['code'], 'name' => $definition['name'],
                    'path' => $definition['path'], 'sort_order' => $definition['sort_order'],
                    'permission_view' => $definition['permission_view'],
                    'permission_create' => $definition['permission_create'],
                    'permission_update' => $definition['permission_update'],
                    'permission_delete' => $definition['permission_delete'],
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            // Only annotate untouched baseline labels, never hide/disable these
            // operational menus before their I08/I09 replacement goes live.
            foreach ([
                'pur-v2-approval-admin-override' => 'Persetujuan Dana · Administrator Default Override',
                'pur-v2-approval-executive-cross-chamber' => 'Executive Persetujuan · Lintas Chamber (Override)',
            ] as $code => $defaultName) {
                DB::table('access_menus')->where('code', $code)
                    ->where('portal_id', $portalId)->where('name', $defaultName)
                    ->update(['name' => '[LEGACY · Retire I08/I09] ' . $defaultName, 'updated_at' => $now]);
            }
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Expand-only. Existing Matrix grants/Spatie roles must never be
        // dropped by a reversible deploy. See rollback instructions.
    }
};
