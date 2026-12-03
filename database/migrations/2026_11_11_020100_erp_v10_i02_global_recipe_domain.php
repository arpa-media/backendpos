<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** ERP V10 I02: independent global recipe master; never modifies the V13/legacy recipe schema. */
return new class extends Migration {
    private const MASTER = 'cogs_v10_global_recipes';
    private const VERSIONS = 'cogs_v10_global_recipe_versions';
    private const ITEMS = 'cogs_v10_global_recipe_items';

    public function up(): void
    {
        foreach (['stk_skus', 'stk_uoms', 'stk_uom_conversions', 'cogs_recipes', 'access_portals', 'access_menus', 'permissions', 'access_role_portal_permissions', 'access_role_menu_permissions', 'user_access_assignments'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("ERP V10 I02 prerequisite table missing: {$table}");
            }
        }
        $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
        $dashboard = DB::table('access_menus')->where('code', 'erp-v10-cogs-dashboard')->first();
        if (! $portal || ! $dashboard || (string) $dashboard->portal_id !== (string) $portal->id) {
            throw new RuntimeException('ERP V10 I02 requires applied ERP V10 I01 (COGS portal + dashboard).');
        }

        // Detect incomplete/conflicting prior schemas *before* creating anything.
        $found = array_filter([self::MASTER, self::VERSIONS, self::ITEMS], fn (string $t) => Schema::hasTable($t));
        if (count($found) > 0 && count($found) < 3) {
            throw new RuntimeException('ERP V10 I02 partial global recipe tables detected; do not auto-repair production schema.');
        }
        if (count($found) === 3) {
            foreach ([
                self::MASTER => ['id', 'recipe_code', 'name', 'is_archived'],
                self::VERSIONS => ['id', 'recipe_id', 'version_no', 'name', 'status', 'effective_from', 'lock_version', 'snapshot_hash'],
                self::ITEMS => ['id', 'recipe_version_id', 'sku_id', 'input_quantity', 'base_quantity', 'conversion_snapshot'],
            ] as $table => $columns) {
                foreach ($columns as $column) {
                    if (! Schema::hasColumn($table, $column)) {
                        throw new RuntimeException("ERP V10 I02 table collision: {$table}.{$column} missing.");
                    }
                }
            }
        } else {
            Schema::create(self::MASTER, function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('recipe_code', 48)->unique('cv10_recipe_code_uq');
                $table->string('name', 180);
                $table->boolean('is_archived')->default(false)->index('cv10_recipe_archived_ix');
                $table->ulid('created_by_user_id')->nullable();
                $table->ulid('updated_by_user_id')->nullable();
                $table->timestamps();
            });
            Schema::create(self::VERSIONS, function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('recipe_id');
                $table->unsignedInteger('version_no');
                $table->string('name', 180);
                $table->string('status', 20)->default('draft');
                $table->date('effective_from')->nullable();
                $table->date('effective_to')->nullable();
                $table->decimal('yield_quantity', 24, 8)->default(1);
                $table->text('notes')->nullable();
                $table->unsignedInteger('lock_version')->default(0);
                $table->char('snapshot_hash', 64)->nullable();
                $table->ulid('created_by_user_id')->nullable();
                $table->ulid('updated_by_user_id')->nullable();
                $table->ulid('published_by_user_id')->nullable();
                $table->timestamp('published_at')->nullable();
                $table->timestamps();
                $table->foreign('recipe_id', 'cv10_v_recipe_fk')->references('id')->on(self::MASTER)->restrictOnDelete();
                $table->unique(['recipe_id', 'version_no'], 'cv10_v_recipe_number_uq');
                $table->index(['status', 'effective_from', 'effective_to'], 'cv10_v_effective_ix');
            });
            Schema::create(self::ITEMS, function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('recipe_version_id');
                $table->ulid('sku_id');
                $table->decimal('input_quantity', 24, 8);
                $table->ulid('input_uom_id');
                $table->ulid('base_uom_id');
                $table->decimal('conversion_factor', 24, 8);
                $table->decimal('base_quantity', 24, 8);
                $table->decimal('waste_percentage', 8, 4)->default(0);
                $table->decimal('consumption_base_quantity', 24, 8);
                $table->json('conversion_snapshot');
                $table->text('notes')->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
                $table->foreign('recipe_version_id', 'cv10_i_version_fk')->references('id')->on(self::VERSIONS)->restrictOnDelete();
                $table->foreign('sku_id', 'cv10_i_sku_fk')->references('id')->on('stk_skus')->restrictOnDelete();
                $table->foreign('input_uom_id', 'cv10_i_input_uom_fk')->references('id')->on('stk_uoms')->restrictOnDelete();
                $table->foreign('base_uom_id', 'cv10_i_base_uom_fk')->references('id')->on('stk_uoms')->restrictOnDelete();
                $table->unique(['recipe_version_id', 'sku_id'], 'cv10_i_version_sku_uq');
                $table->index(['sku_id', 'base_uom_id'], 'cv10_i_sku_uom_ix');
            });
        }

        DB::transaction(static function () use ($portal): void {
            $now = now();
            foreach (['view', 'create', 'update', 'delete'] as $action) {
                $name = 'v10.cogs.recipe.'.$action;
                if (! DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert(['name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
                }
            }
            $code = 'erp-v10-cogs-recipes';
            $menu = DB::table('access_menus')->where('code', $code)->first();
            if ($menu && (
                (string) $menu->portal_id !== (string) $portal->id ||
                (string) $menu->path !== '/portal/cogs/recipes' ||
                (string) $menu->permission_view !== 'v10.cogs.recipe.view' ||
                (string) $menu->permission_create !== 'v10.cogs.recipe.create' ||
                (string) $menu->permission_update !== 'v10.cogs.recipe.update' ||
                (string) $menu->permission_delete !== 'v10.cogs.recipe.delete' ||
                ! (bool) $menu->is_active
            )) {
                throw new RuntimeException('ERP V10 I02 recipe menu code collision.');
            }
            if (! $menu) {
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(), 'code' => $code,
                    'portal_id' => $portal->id, 'name' => 'Recipe',
                    'path' => '/portal/cogs/recipes', 'sort_order' => 20,
                    'permission_view' => 'v10.cogs.recipe.view',
                    'permission_create' => 'v10.cogs.recipe.create',
                    'permission_update' => 'v10.cogs.recipe.update',
                    'permission_delete' => 'v10.cogs.recipe.delete',
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            // Deliberately NO Access Matrix grants, model/role permission pivots, or legacy table writes.
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Non-destructive: versions may already be used by future Ingredient mapping and snapshots.
        // To roll back code, use the guarded ZIP rollback script; DB stays intact.
    }
};
