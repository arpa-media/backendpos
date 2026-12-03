<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ga_i14_ticket_media_notes')) return;
        Schema::create('ga_i14_ticket_media_notes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('ticket_id');
            $table->string('media_type', 8);
            $table->ulid('media_id');
            $table->string('description', 500)->default('');
            $table->ulid('created_by_user_id');
            $table->ulid('updated_by_user_id');
            $table->timestamps();
            $table->unique(['media_type', 'media_id'], 'ga_i14_media_id_unique');
            $table->index(['ticket_id', 'media_type'], 'ga_i14_ticket_media_idx');
        });
    }

    public function down(): void
    {
        // Keep descriptions for audit/recovery; do not automatically destroy media metadata.
    }
};
