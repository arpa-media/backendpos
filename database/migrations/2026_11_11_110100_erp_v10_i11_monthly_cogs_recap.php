<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Pure additive category classification and access catalog. No existing table or journal touched. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions', 'access_role_portal_permissions',
            'access_role_menu_permissions', 'stk_categories', 'stk_skus', 'stk_par_stocks',
            'stk_stock_opnames', 'cogs_v10_i08_spoil_evidences'] as $name) {
            if (! Schema::hasTable($name)) throw new RuntimeException('I11 prerequisite missing: '.$name);
        }
        $mapping = 'cogs_v10_i11_category_divisions';
        $audit = 'cogs_v10_i11_category_division_audits';
        if (Schema::hasTable($mapping) xor Schema::hasTable($audit)) {
            throw new RuntimeException('I11 partial schema found. Inspect before migrating.');
        }
        if (! Schema::hasTable($mapping)) {
            Schema::create($mapping, static function (Blueprint $table): void {
                $table->ulid('category_id')->primary();
                $table->string('division', 12);
                $table->ulid('updated_by_user_id')->nullable();
                $table->timestamps();
                $table->foreign('category_id', 'cv10i11_category_fk')->references('id')->on('stk_categories')->restrictOnDelete();
            });
            Schema::create($audit, static function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('category_id');
                $table->string('before_division', 12)->nullable();
                $table->string('after_division', 12);
                $table->ulid('actor_user_id')->nullable();
                $table->timestamp('created_at');
                $table->index(['category_id', 'created_at'], 'cv10i11_cat_audit_ix');
                $table->foreign('category_id', 'cv10i11_audit_category_fk')->references('id')->on('stk_categories')->restrictOnDelete();
            });
        } else {
            foreach ([$mapping => ['category_id', 'division', 'updated_at'],
                $audit => ['id', 'category_id', 'before_division', 'after_division']] as $table => $fields) {
                foreach ($fields as $field) {
                    if (! Schema::hasColumn($table, $field)) throw new RuntimeException("I11 schema collision: {$table}.{$field}");
                }
            }
        }
        DB::transaction(static function (): void {
            $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
            if (! $portal) throw new RuntimeException('I11 requires I01 COGS portal.');
            $now = now();
            foreach (['view', 'update'] as $action) {
                $name = 'v10.cogs.monthly_recap.'.$action;
                if (! DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert(['name' => $name, 'guard_name' => 'web',
                        'created_at' => $now, 'updated_at' => $now]);
                }
            }
            $code = 'erp-v10-cogs-monthly-recap'; $path = '/portal/cogs/monthly-recap';
            $menu = DB::table('access_menus')->where('code', $code)->first();
            if ($menu && ((string) $menu->portal_id !== (string) $portal->id
                || (string) $menu->path !== $path
                || (string) $menu->permission_view !== 'v10.cogs.monthly_recap.view'
                || (string) $menu->permission_update !== 'v10.cogs.monthly_recap.update'
                || ! (bool) $menu->is_active)) {
                throw new RuntimeException('I11 Access Matrix menu collision; refuses overwrite.');
            }
            if (! $menu) {
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(), 'portal_id' => (string) $portal->id,
                    'code' => $code, 'name' => 'Rekap COGS Bulanan', 'path' => $path,
                    'sort_order' => 75, 'permission_view' => 'v10.cogs.monthly_recap.view',
                    'permission_create' => null, 'permission_update' => 'v10.cogs.monthly_recap.update',
                    'permission_delete' => null, 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void
    {
        // Guarded code-only rollback; do not drop category classification/audit/permissions.
    }
};
