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
            if (! Schema::hasTable($table)) throw new RuntimeException("S06 membutuhkan {$table}.");
        }
        $portal = DB::table('access_portals')->where('code', 'warehouse-operations')->where('is_active', true)->first();
        if (! $portal) throw new RuntimeException('Portal Housemade belum aktif di Access Matrix.');
        $menus = [
            ['housemade-spv-s06-schedule', 'Jadwal Kerja', '/warehouse/spv/schedule', 810,
                'warehouse.spv.schedule.view', 'warehouse.spv.schedule.create',
                'warehouse.spv.schedule.update', 'warehouse.spv.schedule.delete'],
            ['housemade-spv-s06-late', 'Data Terlambat', '/warehouse/spv/late', 820,
                'warehouse.spv.late.view', null, null, null],
            ['housemade-spv-s06-approval', 'Approval Absen', '/warehouse/spv/approval-absen', 830,
                'warehouse.spv.approval.view', 'warehouse.spv.approval.approve', null, null],
        ];
        $guard = config('auth.defaults.guard', 'web');
        foreach ($menus as [$code, $name, $path, $sort, $view, $create, $update, $delete]) {
            $existing = DB::table('access_menus')->where('code', $code)->first();
            if ($existing && ((string) $existing->portal_id !== (string) $portal->id
                    || (string) $existing->path !== $path
                    || (string) $existing->permission_view !== $view
                    || (string) ($existing->permission_create ?? '') !== (string) ($create ?? ''))) {
                throw new RuntimeException('Kontrak menu Housemade SPV berbeda; review manual.');
            }
            $id = (string) ($existing->id ?? Str::ulid());
            if (! $existing) {
                DB::table('access_menus')->insert([
                    'id' => $id, 'portal_id' => $portal->id, 'code' => $code,
                    'name' => $name, 'path' => $path, 'sort_order' => $sort,
                    'permission_view' => $view, 'permission_create' => $create,
                    'permission_update' => $update, 'permission_delete' => $delete,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            foreach (array_filter([$view, $create, $update, $delete]) as $permission) {
                Permission::findOrCreate($permission, $guard);
            }
            // No default grant, including ADMIN. Role/level is configured explicitly.
            foreach (DB::table('access_roles')->pluck('id') as $roleId) {
                $exists = DB::table('access_role_menu_permissions')->where('access_role_id', $roleId)
                    ->whereNull('access_level_id')->where('menu_id', $id)->exists();
                if ($exists) continue;
                DB::table('access_role_menu_permissions')->insert([
                    'id' => (string) Str::ulid(), 'access_role_id' => $roleId,
                    'access_level_id' => null, 'menu_id' => $id,
                    'can_view' => false, 'can_create' => false,
                    'can_edit' => false, 'can_delete' => false,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Preserve user-configured grants and audit history.
    }
};
