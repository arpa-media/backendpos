<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** ERP-V5-I05: expose Edit/Delete on the existing SPV Jadwal Kerja menu.
 * Never grant access automatically or overwrite any Access Matrix role decision. */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('access_menus')) {
            throw new RuntimeException('ERP V5 I05 membutuhkan Access Matrix yang sudah dimigrasi.');
        }
        $menu = DB::table('access_menus')->where('code', 'spv-i10-schedule')->first();
        if (!$menu) {
            throw new RuntimeException('ERP V5 I05 membutuhkan menu SPV Jadwal Kerja dari migration I10.');
        }
        $updatePermission = 'spv.hr_schedule.update';
        $deletePermission = 'spv.hr_schedule.delete';
        foreach (['permission_update' => $updatePermission, 'permission_delete' => $deletePermission] as $column => $value) {
            if (!Schema::hasColumn('access_menus', $column)) {
                throw new RuntimeException("ERP V5 I05 membutuhkan kolom {$column} pada access_menus.");
            }
            $old = trim((string) ($menu->{$column} ?? ''));
            if ($old !== '' && $old !== $value) {
                throw new RuntimeException("ERP V5 I05 menolak mengganti permission existing {$column}={$old}.");
            }
        }
        $guard = config('auth.defaults.guard', 'web');
        Permission::findOrCreate($updatePermission, $guard);
        Permission::findOrCreate($deletePermission, $guard);
        DB::table('access_menus')->where('id', $menu->id)->update([
            'permission_update' => $updatePermission,
            'permission_delete' => $deletePermission,
            'updated_at' => now(),
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Preserve the existing menu and role choices. Reverting automatically can break
        // users who were granted Edit/Delete after migration. Reverse manually if required.
    }
};
