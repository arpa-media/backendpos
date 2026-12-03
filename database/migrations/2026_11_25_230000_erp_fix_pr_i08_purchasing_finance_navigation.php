<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** I08: only menu catalog + existing Spatie names; NEVER create user/role grants. */
return new class extends Migration {
    private const PORTAL = 'purchasing';
    private const STAGES = [
        [
            'code' => 'erp-fix-pr-i08-finance-reviewer',
            'name' => 'Finance Reviewer',
            'path' => '/purchasing/finance-reviewer',
            'view' => 'purchasing_v2.approval.finance_reviewer.view',
            'process' => 'purchasing_v2.approval.finance_reviewer.process',
            'sort_order' => 25,
        ],
        [
            'code' => 'erp-fix-pr-i08-finance-approver',
            'name' => 'Finance Approver',
            'path' => '/purchasing/finance-approver',
            'view' => 'purchasing_v2.approval.finance_approver.view',
            'process' => 'purchasing_v2.approval.finance_approver.process',
            'sort_order' => 26,
        ],
    ];

    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new \RuntimeException("I08: {$table} tidak ditemukan; SAFE STOP.");
            }
        }
        $portal = DB::table('access_portals')->where('code', self::PORTAL)->where('is_active', true)->first();
        if (!$portal) throw new \RuntimeException('I08: Portal Purchasing aktif tidak ditemukan; SAFE STOP.');

        $vendor = DB::table('access_menus')->where('code', 'purchasing-vendor-master')->first();
        if (!$vendor || (string) $vendor->portal_id !== (string) $portal->id
            || (string) $vendor->path !== '/purchasing/vendors'
            || (string) $vendor->permission_view !== 'purchasing.vendor.view') {
            throw new \RuntimeException('I08: Matrix Vendor I03 belum siap atau berbeda; SAFE STOP.');
        }
        if (!DB::table('permissions')->where('name', 'purchasing.vendor.view')->where('guard_name', 'web')->exists()) {
            throw new \RuntimeException('I08: Permission Spatie Vendor I03 tidak ada; SAFE STOP.');
        }

        foreach (self::STAGES as $stage) {
            $existing = DB::table('access_menus')->where('code', $stage['code'])->first();
            if ($existing && ((string) $existing->portal_id !== (string) $portal->id
                || (string) $existing->path !== $stage['path']
                || (string) $existing->permission_view !== $stage['view']
                || (string) $existing->permission_update !== $stage['process'])) {
                throw new \RuntimeException("I08: Konflik Matrix {$stage['code']}; SAFE STOP.");
            }
            if (!$existing && DB::table('access_menus')->where('path', $stage['path'])->exists()) {
                throw new \RuntimeException("I08: Route {$stage['path']} sudah digunakan; SAFE STOP.");
            }
            // Require prior stage entitlements. A View grant alone never bypasses Laravel's approval policy.
            foreach ([$stage['view'], $stage['process']] as $permission) {
                if (!DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                    throw new \RuntimeException("I08: Spatie {$permission} tidak ada; SAFE STOP.");
                }
            }
        }

        DB::transaction(static function () use ($portal, $vendor): void {
            $now = now();
            foreach (self::STAGES as $stage) {
                if (DB::table('access_menus')->where('code', $stage['code'])->exists()) continue;
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(),
                    'portal_id' => $portal->id,
                    'code' => $stage['code'], 'name' => $stage['name'], 'path' => $stage['path'],
                    'sort_order' => $stage['sort_order'],
                    'permission_view' => $stage['view'], 'permission_create' => null,
                    'permission_update' => $stage['process'], 'permission_delete' => null,
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            // Preserve administrator custom names, only replace untouched I03 default label.
            if ((string) $vendor->name === 'List Vendor') {
                DB::table('access_menus')->where('id', $vendor->id)
                    ->where('name', 'List Vendor')->update(['name' => 'Manajemen Vendor', 'updated_at' => $now]);
            }
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Non-destructive: no menu/permission deletion (possible live Access Matrix assignments).
        // Rollback of I08 is code-only; future retirement requires an explicit admin-approved plan.
    }
};
