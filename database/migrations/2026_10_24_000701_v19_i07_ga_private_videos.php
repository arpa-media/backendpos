<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ga_v19_videos')) return;

        Schema::create('ga_v19_videos', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('module', 12)->index(); // TICKET / CCTV
            $table->foreignUlid('ticket_id')->nullable()->constrained('ga_tickets')->restrictOnDelete();
            $table->foreignUlid('cctv_request_id')->nullable()->constrained('ga_cctv_requests')->restrictOnDelete();
            $table->foreignUlid('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->uuid('client_upload_id');
            $table->string('status', 20)->default('UPLOADING')->index();
            $table->string('original_name', 240);
            $table->string('source_mime', 120)->nullable();
            $table->unsignedBigInteger('source_bytes');
            $table->char('sha256', 64);
            $table->string('source_path', 400)->nullable();
            $table->string('ready_path', 400)->nullable();
            $table->string('poster_path', 400)->nullable();
            $table->unsignedBigInteger('ready_bytes')->nullable();
            $table->decimal('duration_seconds', 8, 2)->nullable();
            $table->unsignedInteger('video_width')->nullable();
            $table->unsignedInteger('video_height')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('failure_code', 64)->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['uploaded_by_user_id', 'client_upload_id'], 'ga_v19_video_idempotency_unique');
            $table->index(['module', 'ticket_id', 'created_at'], 'ga_v19_video_ticket_list');
            $table->index(['module', 'cctv_request_id', 'created_at'], 'ga_v19_video_cctv_list');
        });
    }

    public function down(): void
    {
        // Intentionally non-destructive: uploaded video metadata are retained.
    }
};
