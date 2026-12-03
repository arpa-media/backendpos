<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ga_asset_repair_events_v19')) {
            Schema::create('ga_asset_repair_events_v19', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('asset_type', 16);
                $table->ulid('asset_id');
                $table->foreignUlid('outlet_id')->constrained('outlets')->restrictOnDelete();
                $table->string('asset_code_snapshot', 100);
                $table->string('asset_name_snapshot', 200);
                $table->date('repair_date');
                $table->string('issue_type', 160);
                $table->string('repair_status', 32)->default('SELESAI');
                $table->string('pic_name', 180)->nullable();
                $table->string('vendor_name', 200)->nullable();
                $table->decimal('repair_cost', 20, 2)->default(0);
                $table->text('description');
                $table->text('repair_action');
                $table->text('notes')->nullable();
                $table->foreignUlid('ticket_id')->nullable()->constrained('ga_tickets')->nullOnDelete();
                $table->string('evidence_disk', 40)->nullable();
                $table->string('evidence_path', 500)->nullable();
                $table->string('evidence_name', 255)->nullable();
                $table->string('evidence_mime', 100)->nullable();
                $table->unsignedBigInteger('evidence_bytes')->nullable();
                $table->uuid('request_key')->nullable()->unique();
                $table->foreignUlid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignUlid('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['asset_type', 'asset_id', 'repair_date'], 'ga_repair_card_history_idx');
                $table->index(['outlet_id', 'repair_date'], 'ga_repair_outlet_date_idx');
                $table->index(['ticket_id', 'repair_date'], 'ga_repair_ticket_date_idx');
            });
        }

        if (! Schema::hasTable('ga_asset_repair_revisions_v19')) {
            Schema::create('ga_asset_repair_revisions_v19', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('repair_id')->constrained('ga_asset_repair_events_v19')->cascadeOnDelete();
                $table->foreignUlid('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->json('before_data')->nullable();
                $table->json('after_data');
                $table->timestamp('created_at')->useCurrent();
                $table->index(['repair_id', 'created_at'], 'ga_repair_revision_time_idx');
            });
        }

        $permissionTable = (string) config('permission.table_names.permissions', 'permissions');
        if (Schema::hasTable($permissionTable)) {
            foreach (['view', 'create', 'update', 'delete'] as $action) {
                DB::table($permissionTable)->insertOrIgnore([
                    'name' => 'ga.asset-repairs.'.$action,
                    'guard_name' => 'web',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
        $this->registerMenu();
        if (app()->bound(PermissionRegistrar::class)) app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function registerMenu(): void
    {
        if (! Schema::hasTable('access_portals') || ! Schema::hasTable('access_menus')) return;
        $portal = DB::table('access_portals')->where('code', 'general-affair')->first();
        if (! $portal) return;
        $now = now();
        $old = DB::table('access_menus')->where('code', 'ga-asset-repairs-v19')->first();
        $menuId = (string) ($old->id ?? Str::ulid());
        DB::table('access_menus')->updateOrInsert(['code' => 'ga-asset-repairs-v19'], [
            'id' => $menuId,
            'portal_id' => (string) $portal->id,
            'name' => 'Kartu Asset & Riwayat Perbaikan',
            'path' => '/general-affair/asset-repairs',
            'sort_order' => 85,
            'permission_view' => 'ga.asset-repairs.view',
            'permission_create' => 'ga.asset-repairs.create',
            'permission_update' => 'ga.asset-repairs.update',
            'permission_delete' => 'ga.asset-repairs.delete',
            'is_active' => true,
            'created_at' => $old->created_at ?? $now,
            'updated_at' => $now,
        ]);

        if (! Schema::hasTable('access_roles') || ! Schema::hasTable('access_role_menu_permissions')) return;
        $levels = Schema::hasTable('access_levels') ? DB::table('access_levels')->pluck('id')->map(fn ($id) => (string) $id)->all() : [];
        foreach (DB::table('access_roles')->get(['id', 'code', 'name']) as $role) {
            $code = strtoupper(trim((string) $role->code));
            $name = strtoupper(trim((string) $role->name));
            $enabled = in_array($code, ['ADMIN', 'ADMINISTRATOR', 'GA', 'GENERAL AFFAIR', 'GENERAL AFFAIRS'], true)
                || in_array($name, ['ADMIN', 'ADMINISTRATOR', 'GA', 'GENERAL AFFAIR', 'GENERAL AFFAIRS'], true);
            foreach (array_merge([null], $levels) as $levelId) {
                $query = DB::table('access_role_menu_permissions')->where('access_role_id', $role->id)->where('menu_id', $menuId);
                $levelId === null ? $query->whereNull('access_level_id') : $query->where('access_level_id', $levelId);
                if ($query->exists()) continue;
                DB::table('access_role_menu_permissions')->insert([
                    'id' => (string) Str::ulid(), 'access_role_id' => (string) $role->id,
                    'access_level_id' => $levelId, 'menu_id' => $menuId,
                    'can_view' => $enabled, 'can_create' => $enabled, 'can_edit' => $enabled, 'can_delete' => false,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Non-destructive: histori dan revisi perbaikan adalah audit trail operasional.
    }
};
