<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'access_roles',
            'access_role_portal_permissions', 'access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("GA I13: tabel {$table} belum tersedia.");
        }
        if (!Schema::hasTable('ga_i13_request_origins')) {
            Schema::create('ga_i13_request_origins', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('kind', 16);
                $table->string('request_id', 36);
                $table->string('company_code', 8);
                $table->string('chamber_code', 40);
                $table->string('outlet_id', 36);
                $table->string('created_by_user_id', 36);
                $table->timestamps();
                $table->unique(['kind', 'request_id'], 'ga_i13_kind_request_uq');
                $table->index(['created_by_user_id', 'company_code', 'chamber_code'], 'ga_i13_owner_scope_idx');
            });
        }
        $now = now();
        $old = DB::table('access_portals')->where('code', 'ga-report-request')->first();
        $portalId = (string) ($old->id ?? Str::ulid());
        DB::table('access_portals')->updateOrInsert(['id' => $portalId], [
            'code' => 'ga-report-request', 'name' => 'Report & Request GA',
            'description' => 'Pengajuan GA lintas Chamber dengan konteks PT dan origin terkunci',
            'sort_order' => 28, 'is_active' => true,
            'created_at' => $old->created_at ?? $now, 'updated_at' => $now,
        ]);
        $chambers = ['operational', 'human-resources', 'finance', 'general-affair',
            'purchasing-procurement', 'brand', 'executive'];
        $guard = config('auth.defaults.guard', 'web');
        foreach ($chambers as $index => $chamber) {
            foreach (['launcher', 'ticketing', 'cctv'] as $kind) {
                $code = 'ga-i13-'.$chamber.'-'.$kind;
                $isLauncher = $kind === 'launcher';
                $path = '/backoffice/ga-i13/'.$chamber.($isLauncher ? '' : '/'.$kind);
                $permissionBase = 'ga.i13.'.str_replace('-', '_', $chamber).'.'.$kind;
                $permission = $permissionBase.'.view';
                Permission::findOrCreate($permission, $guard);
                if (!$isLauncher) {
                    Permission::findOrCreate($permissionBase.'.create', $guard);
                    Permission::findOrCreate($permissionBase.'.update', $guard);
                }
                $existing = DB::table('access_menus')->where('code', $code)->first();
                $id = (string) ($existing->id ?? Str::ulid());
                DB::table('access_menus')->updateOrInsert(['id' => $id], [
                    'portal_id' => $portalId, 'code' => $code,
                    'name' => ($isLauncher ? 'Report & Request GA' : ($kind === 'ticketing' ? 'Ticketing Request' : 'Request CCTV'))
                        .' · '.ucwords(str_replace('-', ' ', $chamber)),
                    'path' => $path, 'sort_order' => 10 + $index * 30 + ($kind === 'launcher' ? 0 : ($kind === 'ticketing' ? 10 : 20)),
                    'permission_view' => $permission,
                    'permission_create' => $isLauncher ? null : $permissionBase.'.create',
                    'permission_update' => $isLauncher ? null : $permissionBase.'.update',
                    'permission_delete' => null, 'is_active' => true,
                    'created_at' => $existing->created_at ?? $now, 'updated_at' => $now,
                ]);
                // ADMIN can configure and test the new launcher by default.
                // Respect existing per-role and per-level decisions exactly.
                foreach (DB::table('access_roles')->where('code', 'ADMIN')->pluck('id') as $roleId) {
                    $present = DB::table('access_role_menu_permissions')->where('access_role_id', $roleId)
                        ->whereNull('access_level_id')->where('menu_id', $id)->exists();
                    if ($present) continue;
                    DB::table('access_role_menu_permissions')->insert([
                        'id' => (string) Str::ulid(), 'access_role_id' => $roleId,
                        'access_level_id' => null, 'menu_id' => $id,
                        'can_view' => true, 'can_create' => !$isLauncher,
                        'can_edit' => !$isLauncher, 'can_delete' => false,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }
        foreach (DB::table('access_roles')->where('code', 'ADMIN')->pluck('id') as $roleId) {
            $present = DB::table('access_role_portal_permissions')->where('access_role_id', $roleId)
                ->whereNull('access_level_id')->where('portal_id', $portalId)->exists();
            if ($present) continue;
            DB::table('access_role_portal_permissions')->insert([
                'id' => (string) Str::ulid(), 'access_role_id' => $roleId,
                'access_level_id' => null, 'portal_id' => $portalId,
                'can_view' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Deliberately non-destructive: preserve request origin and manual Matrix edits.
    }
};
