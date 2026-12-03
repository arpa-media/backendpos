<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I02: new, opt-in workflow storage. No legacy Fund Request / stock / GL DDL or DML.
 *
 * All sidecar children RESTRICT deletions for auditability. Cross-domain IDs remain
 * nullable snapshots (not foreign keys) until access/scope and bridge I03–I05.
 * The runtime's live schema — not the historical SQL dump — is authoritative.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pur_v2_requests')) {
            Schema::create('pur_v2_requests', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('request_number', 64)->nullable()->unique();
                $table->string('external_source_key', 160)->nullable()->unique();
                $table->ulid('legacy_fund_request_id')->nullable()->index();
                $table->string('mode', 20);
                $table->string('category_code', 40)->nullable();
                $table->string('source_chamber', 40);
                $table->string('filter_chamber', 40);
                $table->string('approval_chamber', 40);
                $table->string('scope_type', 16);
                $table->string('company_code', 32);
                $table->ulid('outlet_id')->nullable();
                $table->ulid('requester_user_id');
                $table->string('requester_name_snapshot', 180);
                $table->string('requester_nisj_snapshot', 50)->nullable();
                $table->char('currency', 3)->default('IDR');
                $table->string('status', 48)->default('DRAFT');
                $table->unsignedInteger('lock_version')->default(0);
                $table->json('context_snapshot')->nullable();
                $table->timestamp('status_changed_at')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();

                $table->index(['company_code', 'status', 'created_at'], 'pur_v2_req_company_status_idx');
                $table->index(['source_chamber', 'status', 'created_at'], 'pur_v2_req_chamber_status_idx');
                $table->index(['requester_user_id', 'created_at'], 'pur_v2_req_requester_idx');
                $table->index(['outlet_id', 'status'], 'pur_v2_req_outlet_status_idx');
            });
        }

        if (! Schema::hasTable('pur_v2_request_items')) {
            Schema::create('pur_v2_request_items', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
                $table->unsignedSmallInteger('line_no');
                $table->string('item_name', 255);
                $table->decimal('qty', 18, 4);
                $table->string('uom', 64);
                $table->decimal('estimated_unit_price', 20, 2)->nullable();
                $table->decimal('estimated_total', 20, 2)->nullable();
                $table->text('notes')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->unique(['request_id', 'line_no'], 'pur_v2_item_request_line_uq');
            });
        }

        if (! Schema::hasTable('pur_v2_approval_tasks')) {
            Schema::create('pur_v2_approval_tasks', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
                $table->string('step_code', 64);
                $table->unsignedSmallInteger('round_no')->default(1);
                $table->string('status', 24)->default('PENDING');
                $table->string('assigned_role', 64)->nullable();
                $table->string('assigned_access_level', 64)->nullable();
                $table->ulid('assigned_user_id')->nullable();
                $table->ulid('decided_by_user_id')->nullable();
                $table->string('decision', 24)->nullable();
                $table->text('decision_reason')->nullable();
                $table->json('actor_snapshot')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->timestamps();

                $table->index(['request_id', 'step_code', 'status'], 'pur_v2_approval_req_step_idx');
                $table->index(['assigned_user_id', 'status'], 'pur_v2_approval_assignee_idx');
            });
        }

        if (! Schema::hasTable('pur_v2_request_events')) {
            Schema::create('pur_v2_request_events', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
                $table->unsignedBigInteger('sequence_no');
                $table->string('action_code', 64);
                $table->string('from_status', 48);
                $table->string('to_status', 48);
                $table->ulid('actor_user_id');
                $table->json('actor_snapshot')->nullable();
                $table->text('reason')->nullable();
                $table->string('idempotency_key', 120);
                $table->char('operation_fingerprint', 64);
                $table->json('metadata')->nullable();
                $table->timestamp('occurred_at');
                $table->timestamps();

                $table->unique(['request_id', 'sequence_no'], 'pur_v2_evt_request_seq_uq');
                $table->unique(['request_id', 'idempotency_key'], 'pur_v2_evt_request_idem_uq');
                $table->index(['request_id', 'occurred_at'], 'pur_v2_evt_request_date_idx');
            });
        }
    }

    public function down(): void
    {
        // Only V2 sidecar data: never touch pur_fund_requests, PO, GR, stocks or GL.
        Schema::dropIfExists('pur_v2_request_events');
        Schema::dropIfExists('pur_v2_approval_tasks');
        Schema::dropIfExists('pur_v2_request_items');
        Schema::dropIfExists('pur_v2_requests');
    }
};
