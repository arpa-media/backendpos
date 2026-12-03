<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pur_v2_request_attachments')) return;
        Schema::create('pur_v2_request_attachments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
            $table->string('document_type', 32); // QUOTATION or SUPPORT
            $table->string('original_name', 255);
            $table->string('mime_type', 120);
            $table->string('storage_disk', 32)->default('local');
            $table->string('storage_path', 500);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->ulid('uploaded_by_user_id');
            $table->timestamps();
            $table->index(['request_id', 'document_type'], 'pur_v2_att_req_type_idx');
        });
    }

    public function down(): void
    {
        // Never cascade into existing ledger, PR, PO or sidecar requests.
        Schema::dropIfExists('pur_v2_request_attachments');
    }
};
