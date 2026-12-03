<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** ERP V10 I04: additive ingredient mappings; zero grants, no backfill, no old ledger rewrite. */
return new class extends Migration {
    private const MAPPINGS = 'cogs_v10_ingredient_mappings';
    private const AUDITS = 'cogs_v10_ingredient_mapping_audits';

    public function up(): void
    {
        foreach ([
            'outlets', 'products', 'product_variants', 'outlet_product',
            'pos_modifiers', 'pos_modifier_notes', 'pos_modifier_assignments',
            'cogs_v10_global_recipes', 'cogs_v10_global_recipe_versions',
            'access_portals', 'access_menus', 'permissions',
            'access_role_portal_permissions', 'access_role_menu_permissions', 'user_access_assignments',
        ] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException("ERP V10 I04 missing prerequisite {$table}");
        }
        $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
        $recipeMenu = DB::table('access_menus')->where('code', 'erp-v10-cogs-recipes')->where('is_active', true)->first();
        if (! $portal || ! $recipeMenu || (string) $recipeMenu->portal_id !== (string) $portal->id) {
            throw new RuntimeException('ERP V10 I04 requires migrated I01 and I02 COGS portal/Recipe access.');
        }
        $foundMappings = Schema::hasTable(self::MAPPINGS);
        $foundAudits = Schema::hasTable(self::AUDITS);
        if ($foundMappings xor $foundAudits) {
            throw new RuntimeException('ERP V10 I04 partial schema: fail closed, DBA manual review required.');
        }
        if ($foundMappings) {
            foreach ([
                self::MAPPINGS => ['id', 'outlet_id', 'product_id', 'variant_id', 'modifier_id', 'modifier_note_id', 'slot_hash', 'recipe_id', 'recipe_version_id', 'mapping_type', 'effective_from', 'effective_to', 'lock_version'],
                self::AUDITS => ['id', 'mapping_id', 'action', 'before_data', 'after_data', 'actor_user_id', 'created_at'],
            ] as $table => $columns) {
                foreach ($columns as $column) {
                    if (! Schema::hasColumn($table, $column)) throw new RuntimeException("ERP V10 I04 schema collision: {$table}.{$column}");
                }
            }
        } else {
            Schema::create(self::MAPPINGS, static function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('outlet_id');
                $table->ulid('product_id');
                $table->ulid('variant_id');
                $table->ulid('modifier_id')->nullable();
                $table->ulid('modifier_note_id')->nullable();
                $table->char('slot_hash', 64);
                $table->ulid('recipe_id');
                $table->ulid('recipe_version_id');
                $table->string('mapping_type', 16); // full | additive
                $table->date('effective_from');
                $table->date('effective_to')->nullable();
                $table->unsignedInteger('lock_version')->default(0);
                $table->ulid('created_by_user_id')->nullable();
                $table->ulid('updated_by_user_id')->nullable();
                $table->timestamps();
                $table->foreign('outlet_id', 'cv10m_outlet_fk')->references('id')->on('outlets')->restrictOnDelete();
                $table->foreign('product_id', 'cv10m_product_fk')->references('id')->on('products')->restrictOnDelete();
                $table->foreign('variant_id', 'cv10m_variant_fk')->references('id')->on('product_variants')->restrictOnDelete();
                $table->foreign('modifier_id', 'cv10m_mod_fk')->references('id')->on('pos_modifiers')->restrictOnDelete();
                $table->foreign('modifier_note_id', 'cv10m_note_fk')->references('id')->on('pos_modifier_notes')->restrictOnDelete();
                $table->foreign('recipe_id', 'cv10m_recipe_fk')->references('id')->on('cogs_v10_global_recipes')->restrictOnDelete();
                $table->foreign('recipe_version_id', 'cv10m_version_fk')->references('id')->on('cogs_v10_global_recipe_versions')->restrictOnDelete();
                // Date ranges are checked with a locked outlet_product row in application transaction.
                $table->unique(['slot_hash', 'effective_from'], 'cv10m_slot_start_uq');
                $table->index(['outlet_id', 'product_id', 'variant_id', 'effective_from'], 'cv10m_target_date_ix');
                $table->index(['recipe_version_id', 'effective_from'], 'cv10m_recipe_date_ix');
            });
            Schema::create(self::AUDITS, static function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('mapping_id');
                $table->string('action', 32);
                $table->json('before_data')->nullable();
                $table->json('after_data');
                $table->ulid('actor_user_id')->nullable();
                $table->timestamp('created_at');
                $table->foreign('mapping_id', 'cv10a_mapping_fk')->references('id')->on(self::MAPPINGS)->restrictOnDelete();
                $table->index(['mapping_id', 'created_at'], 'cv10a_mapping_date_ix');
            });
        }

        // Add only catalog definitions. Existing role/menu permission grants are never populated.
        DB::transaction(static function () use ($portal): void {
            $now = now();
            foreach (['view', 'create', 'update', 'delete'] as $action) {
                $name = 'v10.cogs.ingredient.'.$action;
                if (! DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert(['name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
                }
            }
            $menu = DB::table('access_menus')->where('code', 'erp-v10-cogs-ingredient')->first();
            if ($menu && ((string) $menu->portal_id !== (string) $portal->id
                || (string) $menu->path !== '/portal/cogs/ingredient'
                || (string) $menu->permission_view !== 'v10.cogs.ingredient.view'
                || (string) $menu->permission_create !== 'v10.cogs.ingredient.create'
                || (string) $menu->permission_update !== 'v10.cogs.ingredient.update'
                || (string) $menu->permission_delete !== 'v10.cogs.ingredient.delete'
                || ! (bool) $menu->is_active)) {
                throw new RuntimeException('ERP V10 I04 Ingredient Access Matrix menu collision.');
            }
            if (! $menu) {
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(), 'code' => 'erp-v10-cogs-ingredient',
                    'portal_id' => $portal->id, 'name' => 'Ingredient',
                    'path' => '/portal/cogs/ingredient', 'sort_order' => 30,
                    'permission_view' => 'v10.cogs.ingredient.view',
                    'permission_create' => 'v10.cogs.ingredient.create',
                    'permission_update' => 'v10.cogs.ingredient.update',
                    'permission_delete' => 'v10.cogs.ingredient.delete',
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Do not drop immutable ingredient mapping history, audit trail, or permissions.
        // Code rollback is handled by guarded installer; DBA must approve any future DB retirement.
    }
};
