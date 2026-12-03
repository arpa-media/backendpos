<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'access_roles', 'access_role_menu_permissions', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("S05 membutuhkan tabel {$table}.");
            }
        }
        $portal = DB::table('access_portals')->where('code', 'spv')->where('is_active', true)->first();
        if (! $portal) throw new RuntimeException('S05 membutuhkan portal SPV aktif pada Access Matrix.');

        $code = 'spv-s05-approval-absen';
        $existing = DB::table('access_menus')->where('code', $code)->first();
        if (! $existing) {
            $now = now();
            $id = (string) Str::ulid();
            DB::table('access_menus')->insert([
                'id' => $id, 'portal_id' => $portal->id, 'code' => $code,
                'name' => 'Approval Absen', 'path' => '/spv/approval-absen',
                'sort_order' => 85, 'is_active' => true,
                'permission_view' => 'spv.hr_approval.view',
                // Access Matrix Create is the SPV decision/Approve permission.
                'permission_create' => 'spv.hr_approval.approve',
                'permission_update' => null, 'permission_delete' => null,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        } else {
            if ((string) $existing->portal_id !== (string) $portal->id
                || (string) $existing->path !== '/spv/approval-absen'
                || (string) $existing->permission_view !== 'spv.hr_approval.view'
                || (string) $existing->permission_create !== 'spv.hr_approval.approve') {
                throw new RuntimeException('Menu S05 telah digunakan dengan kontrak berbeda; review manual.');
            }
            $id = (string) $existing->id;
        }

        $guard = config('auth.defaults.guard', 'web');
        Permission::findOrCreate('spv.hr_approval.view', $guard);
        Permission::findOrCreate('spv.hr_approval.approve', $guard);

        // Register in the Access Matrix with NO automatic View/Approve grants.
        // Admin can explicitly enable View/Create for a selected role/level.
        foreach (DB::table('access_roles')->pluck('id') as $roleId) {
            $exists = DB::table('access_role_menu_permissions')
                ->where('access_role_id', $roleId)->whereNull('access_level_id')
                ->where('menu_id', $id)->exists();
            if ($exists) continue;
            DB::table('access_role_menu_permissions')->insert([
                'id' => (string) Str::ulid(), 'access_role_id' => $roleId,
                'access_level_id' => null, 'menu_id' => $id,
                'can_view' => false, 'can_create' => false,
                'can_edit' => false, 'can_delete' => false,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Preserve explicit Access Matrix grants and audit history on rollback.
    }
};
