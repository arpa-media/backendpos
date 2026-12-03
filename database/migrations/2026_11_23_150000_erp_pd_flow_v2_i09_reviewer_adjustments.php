<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['pur_v2_requests','pur_v2_realizations','pur_v2_request_events','pur_v2_tax_reviews'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("I09 membutuhkan baseline I10/I13: {$table}");
        }
        if (!Schema::hasTable('pur_v2_i09_reviewer_snapshots')) {
            Schema::create('pur_v2_i09_reviewer_snapshots',function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
                $t->foreignUlid('realization_id')->constrained('pur_v2_realizations')->restrictOnDelete();
                $t->string('company_code',32);
                $t->unsignedInteger('revision');
                $t->string('status',32); // ALIGNED / CORRECTION_REQUIRED (no approval/GL authority)
                $t->decimal('requester_actual_total',20,2);
                $t->decimal('reviewed_actual_total',20,2);
                $t->decimal('discount_amount',20,2);
                $t->decimal('deduction_amount',20,2);
                $t->decimal('dpp',20,2);
                $t->unsignedSmallInteger('ppn_rate_bps');
                $t->unsignedSmallInteger('pph_rate_bps');
                $t->decimal('ppn_amount',20,2);
                $t->decimal('pph_amount',20,2);
                $t->decimal('net_after_withholding',20,2);
                $t->json('lines_snapshot');
                $t->json('required_document_types');
                $t->text('reviewer_note')->nullable();
                $t->ulid('reviewer_user_id');
                $t->ulid('review_event_id')->unique();
                $t->string('idempotency_key',100);
                $t->char('operation_fingerprint',64);
                $t->timestamps();
                $t->unique(['request_id','revision'],'pdv2_i09_request_revision_uq');
                $t->unique(['request_id','idempotency_key'],'pdv2_i09_request_idempotency_uq');
                $t->index(['company_code','created_at'],'pdv2_i09_company_created_idx');
            });
        }
    }

    public function down(): void
    {
        // Intentionally retained. Audit/review snapshots cannot be silently deleted.
    }
};
