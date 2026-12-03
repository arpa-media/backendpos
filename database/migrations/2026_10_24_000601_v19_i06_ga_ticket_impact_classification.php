<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ga_ticket_impact_classifications')) return;

        Schema::create('ga_ticket_impact_classifications', function (Blueprint $table): void {
            $table->foreignUlid('ticket_id')->primary()->constrained('ga_tickets')->cascadeOnDelete();
            $table->string('pattern', 5);
            $table->string('quadrant', 2);
            $table->string('priority', 2);
            $table->string('rule_source', 32);
            $table->text('rule_note')->nullable();
            $table->string('linked_asset_type', 16)->nullable();
            $table->ulid('linked_asset_id')->nullable();
            $table->string('linked_asset_label', 320)->nullable();
            $table->foreignUlid('classified_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['quadrant', 'created_at'], 'ga_ticket_impacts_quadrant_idx');
            $table->index(['linked_asset_type', 'linked_asset_id'], 'ga_ticket_impacts_link_idx');
        });
    }

    public function down(): void
    {
        // Deliberately non-destructive; preserve audit classification history.
    }
};
