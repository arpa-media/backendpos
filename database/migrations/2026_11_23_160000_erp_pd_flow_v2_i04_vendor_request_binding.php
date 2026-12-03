<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** PRv2-sidecar only; preserve historical requester snapshot after Finance binding. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['pur_v2_requests', 'pd_v2_vendors', 'pd_v2_vendor_events'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException("ERP-PD-FLOW-V2-I04 requires {$table}; apply I03 migration first.");
            }
        }
        foreach (['pd_v2_request_vendor_bindings', 'pd_v2_request_vendor_events'] as $table) {
            if (Schema::hasTable($table)) throw new RuntimeException("I04 {$table} collision; SAFE STOP.");
        }
        Schema::create('pd_v2_request_vendor_bindings', static function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete()->unique('pdv4_req_unique');
            $t->ulid('requester_vendor_id')->nullable(); // hint only, not final Finance resolution
            $t->json('requester_snapshot');
            $t->text('requester_bank_ciphertext')->nullable();
            $t->char('requester_bank_last4', 4)->nullable();
            $t->text('requester_npwp_ciphertext')->nullable();
            $t->char('requester_npwp_last4', 4)->nullable();
            $t->ulid('resolved_vendor_id')->nullable();
            $t->json('resolved_snapshot')->nullable(); // immutable decision-time master details
            $t->string('resolution_status', 24)->default('PROPOSED');
            $t->unsignedInteger('version')->default(1);
            $t->ulid('requester_user_id');
            $t->ulid('resolved_by_user_id')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->index(['requester_vendor_id'], 'pdv4_req_vendor_hint_idx');
            $t->index(['resolved_vendor_id'], 'pdv4_resolved_vendor_idx');
        });
        Schema::create('pd_v2_request_vendor_events', static function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
            $t->string('event_type', 24);
            $t->unsignedInteger('from_version')->nullable();
            $t->unsignedInteger('to_version');
            $t->string('idempotency_key', 120);
            $t->char('operation_fingerprint', 64);
            $t->json('safe_snapshot'); // no plaintext bank/NPWP
            $t->ulid('actor_user_id');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['request_id', 'idempotency_key'], 'pdv4_event_req_key_uq');
            $t->index(['request_id', 'created_at'], 'pdv4_event_req_date_idx');
        });
    }

    public function down(): void
    {
        // A vendor snapshot is financial-document evidence: never destroy it.
    }
};
