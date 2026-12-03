<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** I10 additive, no alterations to legacy PO, Finance, or warehouse tables. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['pur_v2_requests','pur_v2_request_items','pur_v2_request_events','pur_v2_disbursements'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("Jalankan migration I02–I09 terlebih dahulu: {$table}.");
        }
        if (!Schema::hasTable('pur_v2_realizations')) {
            Schema::create('pur_v2_realizations', function(Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete()->unique();
                $t->foreignUlid('disbursement_id')->constrained('pur_v2_disbursements')->restrictOnDelete()->unique();
                $t->string('company_code',32);
                $t->char('currency',3)->default('IDR');
                $t->decimal('released_amount',20,2);
                $t->decimal('actual_total',20,2);
                $t->decimal('difference_amount',20,2);
                $t->string('classification',16); // SESUAI, KURANG, LEBIH (fund balance)
                $t->string('status',24)->default('SUBMITTED'); // never marks settlement
                $t->text('requester_note')->nullable();
                $t->ulid('submitted_by_user_id');
                $t->ulid('submit_event_id')->unique();
                $t->timestamp('submitted_at');
                $t->timestamps();
                $t->index(['company_code','status','submitted_at'],'pur_v2_real_company_status_idx');
            });
        }
        if (!Schema::hasTable('pur_v2_realization_lines')) {
            Schema::create('pur_v2_realization_lines',function(Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->foreignUlid('realization_id')->constrained('pur_v2_realizations')->restrictOnDelete();
                $t->foreignUlid('request_item_id')->constrained('pur_v2_request_items')->restrictOnDelete()->unique();
                $t->unsignedSmallInteger('line_no');
                $t->string('item_name_snapshot',255);
                $t->string('uom_snapshot',64);
                $t->decimal('requested_qty_snapshot',18,4);
                $t->decimal('actual_qty',18,4);
                $t->decimal('actual_amount',20,2);
                $t->string('note',500)->nullable();
                $t->timestamps();
                $t->unique(['realization_id','line_no'],'pur_v2_real_line_uq');
            });
        }
        if (!Schema::hasTable('pur_v2_realization_documents')) {
            Schema::create('pur_v2_realization_documents',function(Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->foreignUlid('realization_id')->constrained('pur_v2_realizations')->restrictOnDelete();
                $t->string('document_type',20); // INVOICE / SUPPORT
                $t->string('storage_disk',20)->default('local');
                $t->string('storage_path',400);
                $t->string('original_name',255);
                $t->string('mime_type',80);
                $t->unsignedBigInteger('size_bytes');
                $t->char('sha256',64);
                $t->ulid('uploaded_by_user_id');
                $t->timestamps();
                $t->unique(['realization_id','document_type'],'pur_v2_real_doc_type_uq');
            });
        }
    }
    public function down(): void
    {
        // Financial evidence is immutable; use domain-specific reset tool I18, never routine rollback.
    }
};
