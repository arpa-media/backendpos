<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('access_menus')) {
            throw new RuntimeException('ERP V7 I11: access_menus belum ada.');
        }
        // Reuse SPV I12 menu, never create new role/portal or grant access silently.
        $menu = DB::table('access_menus')->where('code', 'spv-i12-kpi-squad')->first();
        if (!$menu) throw new RuntimeException('ERP V7 I11 membutuhkan migrasi SPV I12 Access Matrix terlebih dahulu.');

        $mapping = [
            'permission_create' => 'spv.kpi_squad.create',
            'permission_update' => 'spv.kpi_squad.update',
            'permission_delete' => 'spv.kpi_squad.delete',
        ];
        $changes = [];
        foreach ($mapping as $column => $permission) {
            Permission::findOrCreate($permission, config('auth.defaults.guard', 'web'));
            // Do not replace a permission name configured by a more recent deployment.
            if (trim((string) ($menu->{$column} ?? '')) === '') $changes[$column] = $permission;
        }
        if ($changes !== []) {
            $changes['updated_at'] = now();
            DB::table('access_menus')->where('id', $menu->id)->update($changes);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Non-destructive: preserve explicit Matrix grants, menu and Spatie permissions.
    }
};
