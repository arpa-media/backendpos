<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'user_access_assignments',
            'access_role_menu_permissions', 'access_role_portal_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I16 needs '.$table);
        }
        $portal = DB::table('access_portals')->where('code', 'finance')
            ->where('is_active', true)->first(['id']);
        if (!$portal) throw new RuntimeException('Finance portal unavailable.');
        $code = 'finance-i16-coa-parity'; $path = '/finance/report-coa-pt-parity';
        $permission = 'finance.report_coa_parity.view';
        $existing = DB::table('access_menus')->where('code', $code)->first();
        if ($existing && ((string) $existing->portal_id !== (string) $portal->id
            || (string) $existing->path !== $path
            || (string) $existing->permission_view !== $permission)) {
            throw new RuntimeException('I16 menu collision; safe stop before writes.');
        }
        if (DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('path', $path)->where('code', '!=', $code)->exists()) {
            throw new RuntimeException('I16 route path already owned by another menu.');
        }
        Permission::findOrCreate($permission, 'web'); // catalog only, never grant role.
        if (!$existing) DB::table('access_menus')->insert([
            'id' => (string) Str::ulid(), 'portal_id' => $portal->id,
            'code' => $code, 'name' => 'Audit Laporan CoA PT', 'path' => $path,
            'sort_order' => 196, 'permission_view' => $permission,
            'permission_create' => null, 'permission_update' => null,
            'permission_delete' => null, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // No Access Matrix grants, no Spatie role sync; operator configures in UM.
    }

    public function down(): void
    {
        throw new RuntimeException('I16 Access Matrix financial audit catalog is forward-only.');
    }
};
