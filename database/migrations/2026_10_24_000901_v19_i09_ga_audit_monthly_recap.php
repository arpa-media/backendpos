<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V19-I09-HF01: short FK identifiers, and repair after partial MySQL DDL.
 * MySQL may preserve a table even when its later ADD FOREIGN KEY failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ga_audit_damage_quantities_v19')) {
            Schema::create('ga_audit_damage_quantities_v19', function (Blueprint $table): void {
                $table->foreignUlid('audit_line_id')->primary();
                $table->decimal('damaged_qty', 14, 3);
                $table->string('damage_note', 1000)->nullable();
                $table->foreignUlid('updated_by_user_id')->nullable();
                $table->timestamps();
            });
        }
        $this->ensureForeign('ga_audit_damage_quantities_v19', 'audit_line_id',
            'ga_inventory_audit_lines', 'ga_i09_damage_line_fk', 'cascade');
        $this->ensureForeign('ga_audit_damage_quantities_v19', 'updated_by_user_id',
            'users', 'ga_i09_damage_actor_fk', 'set null');

        if (! Schema::hasTable('ga_inventory_purchase_verifications_v19')) {
            Schema::create('ga_inventory_purchase_verifications_v19', function (Blueprint $table): void {
                $table->foreignUlid('movement_id')->primary();
                $table->string('status', 16); // CONFIRMED | REJECTED
                $table->decimal('verified_qty', 14, 3)->default(0);
                $table->string('document_reference', 180)->nullable();
                $table->text('verification_note')->nullable();
                $table->foreignUlid('verified_by_user_id')->nullable();
                $table->timestamp('verified_at');
                $table->timestamps();
                $table->index(['status', 'verified_at'], 'ga_purchase_verified_status_idx');
            });
        }
        $this->ensureForeign('ga_inventory_purchase_verifications_v19', 'movement_id',
            'ga_inventory_movements', 'ga_i09_purchase_move_fk', 'cascade');
        $this->ensureForeign('ga_inventory_purchase_verifications_v19', 'verified_by_user_id',
            'users', 'ga_i09_purchase_actor_fk', 'set null');

        if (! Schema::hasTable('ga_inventory_audit_i09_changes')) {
            Schema::create('ga_inventory_audit_i09_changes', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('entity_type', 16); // DAMAGE | PURCHASE
                $table->ulid('entity_id');
                $table->json('before_data')->nullable();
                $table->json('after_data');
                $table->foreignUlid('actor_user_id')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['entity_type', 'entity_id', 'created_at'], 'ga_i09_changes_entity_idx');
            });
        }
        $this->ensureForeign('ga_inventory_audit_i09_changes', 'actor_user_id',
            'users', 'ga_i09_change_actor_fk', 'set null');
    }

    /** Detect existing FK by its column, including auto-named legacy keys. */
    private function ensureForeign(string $tableName, string $column, string $references,
        string $constraint, string $onDelete): void
    {
        $exists = collect(Schema::getForeignKeys($tableName))->contains(
            fn (array $foreign): bool => in_array($column, $foreign['columns'] ?? [], true)
        );
        if ($exists) return;

        Schema::table($tableName, function (Blueprint $table) use ($column, $references, $constraint, $onDelete): void {
            $table->foreign($column, $constraint)->references('id')->on($references)->onDelete($onDelete);
        });
    }

    public function down(): void
    {
        // Preserve all audit evidence; rollback intentionally non-destructive.
    }
};
