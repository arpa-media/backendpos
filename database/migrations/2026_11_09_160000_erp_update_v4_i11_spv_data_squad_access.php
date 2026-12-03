<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'access_roles', 'access_role_menu_permissions'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException("I11 membutuhkan {$table} dari Access Matrix.");
        }
        $portal = DB::table('access_portals')->where('code', 'spv')->first();
        if (! $portal) throw new RuntimeException('I11 membutuhkan portal SPV yang sudah terdaftar.');
        $now = now();
        $view = 'spv.data_squad.view';
        $create = 'spv.data_squad.create';
        $guard = config('auth.defaults.guard', 'web');
        Permission::findOrCreate($view, $guard);
        Permission::findOrCreate($create, $guard);
        $old = DB::table('access_menus')->where('code', 'spv-v4-i11-data-squad')->first();
        $menuId = (string) ($old->id ?? Str::ulid());
        DB::table('access_menus')->updateOrInsert(['id' => $menuId], [
            'portal_id' => $portal->id,
            'code' => 'spv-v4-i11-data-squad',
            'name' => 'Data Squad',
            'path' => '/spv/data-squad',
            'sort_order' => 100,
            'permission_view' => $view,
            'permission_create' => $create,
            'permission_update' => null,
            'permission_delete' => null,
            'is_active' => true,
            'created_at' => $old->created_at ?? $now,
            'updated_at' => $now,
        ]);
        // New entries only. No writes to existing role/level explicit decisions.
        foreach (DB::table('access_roles')->whereIn('code', ['ADMIN', 'EXECUTIVE', 'SPV'])->pluck('id') as $roleId) {
            if (DB::table('access_role_menu_permissions')->where('access_role_id', $roleId)
                ->whereNull('access_level_id')->where('menu_id', $menuId)->exists()) continue;
            DB::table('access_role_menu_permissions')->insert([
                'id' => (string) Str::ulid(), 'access_role_id' => $roleId,
                'access_level_id' => null, 'menu_id' => $menuId,
                'can_view' => true, 'can_create' => false, 'can_edit' => false, 'can_delete' => false,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Preserve explicit decisions and permission audit history during code rollback.
    }
};
