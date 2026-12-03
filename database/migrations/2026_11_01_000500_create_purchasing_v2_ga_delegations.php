<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sidecar only. No mutation to GA ticket, Purchasing legacy, Warehouse or GL. */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('pur_v2_ga_reviews')) {
            Schema::create('pur_v2_ga_reviews', function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
                $t->string('company_code',32);
                $t->string('category_code',40);
                $t->ulid('ga_task_id');
                $t->ulid('ga_executor_user_id');
                $t->string('vendor_name',180);
                $t->string('ga_ticket_number',80)->nullable();
                $t->ulid('ga_ticket_id')->nullable();
                $t->unsignedSmallInteger('warranty_months')->default(0);
                $t->text('warranty_note')->nullable();
                $t->text('ga_notes')->nullable();
                $t->decimal('estimated_total',20,2);
                $t->json('estimated_items_snapshot');
                $t->string('status',30)->default('SUBMITTED');
                $t->ulid('submit_event_id');
                $t->timestamp('submitted_at');
                $t->ulid('requester_confirmed_by_user_id')->nullable();
                $t->ulid('requester_confirmation_event_id')->nullable();
                $t->text('requester_confirmation_note')->nullable();
                $t->timestamp('requester_confirmed_at')->nullable();
                $t->timestamps();
                $t->unique('request_id','pur_v2_ga_review_request_uq');
                $t->index(['company_code','status'],'pur_v2_ga_review_company_status_idx');
                $t->index(['ga_executor_user_id','status'],'pur_v2_ga_review_executor_idx');
            });
        }
    }
    public function down():void { Schema::dropIfExists('pur_v2_ga_reviews'); }
};
