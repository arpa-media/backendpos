<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        foreach (['pur_v2_requests','pur_v2_request_events','pur_v2_realizations',
            'pur_v2_i09_reviewer_snapshots','pur_v2_shortfalls','pur_v2_surplus_returns','pur_v2_tax_reviews'] as $name) {
            if (!Schema::hasTable($name)) throw new RuntimeException("I10 requires live I09 + I11–I13 schema: {$name}");
        }
        if (!Schema::hasTable('pur_v2_i10_beneficiaries')) {
            Schema::create('pur_v2_i10_beneficiaries',function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete()->unique();
                $t->string('company_code',32);
                $t->string('bank_name',100);
                $t->string('account_holder',150);
                $t->text('account_number_ciphertext');
                $t->string('account_number_masked',36);
                $t->char('account_fingerprint',64);
                $t->string('status',24)->default('PENDING_REVIEW'); // no self-verified bank
                $t->ulid('saved_by_user_id');
                $t->ulid('save_event_id')->unique();
                $t->ulid('verified_by_user_id')->nullable();
                $t->ulid('verify_event_id')->nullable()->unique();
                $t->text('verification_note')->nullable();
                $t->timestamp('verified_at')->nullable();
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('pur_v2_i10_correction_responses')) {
            Schema::create('pur_v2_i10_correction_responses',function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->foreignUlid('request_id')->constrained('pur_v2_requests')->restrictOnDelete();
                $t->foreignUlid('i09_snapshot_id')->constrained('pur_v2_i09_reviewer_snapshots')->restrictOnDelete();
                $t->string('company_code',32);
                $t->string('decision',16); // ACKNOWLEDGE or DISPUTE; not I10 mutation
                $t->string('status',24)->default('PENDING_REVIEW');
                $t->text('requester_note');
                $t->string('storage_disk',20)->nullable();
                $t->string('storage_path',400)->nullable();
                $t->string('original_name',255)->nullable();
                $t->string('mime_type',80)->nullable();
                $t->unsignedBigInteger('size_bytes')->nullable();
                $t->char('sha256',64)->nullable();
                $t->ulid('submitted_by_user_id');
                $t->ulid('submit_event_id')->unique();
                $t->timestamps();
                $t->unique(['request_id','i09_snapshot_id'],'pdv2_i10_one_response_per_review');
                $t->index(['company_code','status','created_at'],'pdv2_i10_response_status_idx');
            });
        }
    }
    public function down():void
    {
        // Financial identity/evidence must survive code rollback. No data drops.
    }
};
