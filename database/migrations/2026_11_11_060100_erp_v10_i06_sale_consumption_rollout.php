<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $required = [
            'outlets', 'sales', 'sale_items', 'sale_item_addons', 'pos_modifiers', 'pos_modifier_notes',
            'cogs_sale_consumptions', 'cogs_sale_consumption_items', 'stk_inventory_balances',
            'stk_inventory_movements', 'stk_skus', 'stk_uoms', 'cogs_v10_ingredient_mappings',
            'cogs_v10_global_recipe_versions', 'cogs_v10_global_recipe_items',
        ];
        foreach ($required as $table) if (! Schema::hasTable($table)) {
            throw new RuntimeException('ERP V10 I06 prerequisite missing: '.$table);
        }
        $tables = [
            'cogs_v10_i06_outlet_rollouts', 'cogs_v10_i06_rollout_audits',
            'cogs_v10_i06_sale_item_selections',
        ];
        $found = array_filter($tables, static fn (string $name): bool => Schema::hasTable($name));
        if ($found && count($found) !== count($tables)) {
            throw new RuntimeException('ERP V10 I06 partial tables found; DBA must assess before proceeding.');
        }
        if (count($found) === count($tables)) {
            foreach ([
                $tables[0] => ['outlet_id', 'is_enabled', 'effective_from'],
                $tables[1] => ['id', 'outlet_id', 'previous_state', 'new_state', 'reason'],
                $tables[2] => ['sale_item_id', 'selections_json', 'source', 'captured_at'],
            ] as $name => $columns) {
                foreach ($columns as $column) if (! Schema::hasColumn($name, $column)) {
                    throw new RuntimeException("ERP V10 I06 schema collision: {$name}.{$column}");
                }
            }
            return;
        }
        Schema::create($tables[0], static function (Blueprint $t): void {
            $t->ulid('outlet_id')->primary();
            $t->boolean('is_enabled')->default(false);
            $t->date('effective_from')->nullable();
            $t->text('reason')->nullable();
            $t->timestamps();
            $t->foreign('outlet_id', 'cv10i06_rollout_outlet_fk')->references('id')->on('outlets')->restrictOnDelete();
        });
        Schema::create($tables[1], static function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->ulid('outlet_id');
            $t->json('previous_state')->nullable();
            $t->json('new_state');
            $t->text('reason');
            $t->timestamp('created_at');
            $t->index(['outlet_id', 'created_at'], 'cv10i06_rollout_audit_ix');
            $t->foreign('outlet_id', 'cv10i06_audit_outlet_fk')->references('id')->on('outlets')->restrictOnDelete();
        });
        Schema::create($tables[2], static function (Blueprint $t): void {
            $t->ulid('sale_item_id')->primary();
            // Future trusted server-side capture. The legacy APK does NOT write this table.
            $t->json('selections_json');
            $t->string('source', 40);
            $t->char('source_fingerprint', 64);
            $t->timestamp('captured_at');
            $t->foreign('sale_item_id', 'cv10i06_capture_item_fk')->references('id')->on('sale_items')->restrictOnDelete();
        });
        // Intentionally NO automatic rollout, historical backfill, or role grants.
    }

    public function down(): void
    {
        // Never drop canonical immutable snapshot and activation audit automatically.
        // Roll back code via APPLY_ERP_V10_I06_SAFE.mjs --rollback.
    }
};
