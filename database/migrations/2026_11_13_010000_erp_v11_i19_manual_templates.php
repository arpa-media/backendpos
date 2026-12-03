<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_v11_company_coas', 'finance_v11_i10_coa_gl_bridges', 'finance_general_postings'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I19 needs I08/I10 migration: '.$table);
        }
        if (!Schema::hasTable('finance_v11_i19_manual_templates')) {
            Schema::create('finance_v11_i19_manual_templates', function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16);
                $t->string('code', 50);
                $t->string('name', 160);
                $t->string('description', 500)->nullable();
                $t->enum('scope_type', ['BOTH', 'OUTLET', 'CHAMBER'])->default('BOTH');
                $t->enum('default_marking', ['MARKING','UNMARKING'])->default('UNMARKING');
                $t->json('lines');
                $t->unsignedInteger('version')->default(1);
                $t->boolean('is_active')->default(true);
                $t->char('created_by',26)->nullable();
                $t->char('updated_by',26)->nullable();
                $t->timestamps();
                $t->unique(['company_code','code'],'v11i19_company_template_uq');
                $t->index(['company_code','is_active'],'v11i19_templates_scope_idx');
            });
        }
        if (!Schema::hasTable('finance_v11_i19_template_audits')) {
            Schema::create('finance_v11_i19_template_audits', function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->char('template_id',26);
                $t->string('action',30);
                $t->json('before_value')->nullable();
                $t->json('after_value')->nullable();
                $t->char('actor_id',26)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['template_id','created_at'],'v11i19_audit_template_idx');
                $t->foreign('template_id','v11i19_audit_template_fk')->references('id')->on('finance_v11_i19_manual_templates')->restrictOnDelete();
            });
        }
        if (!Schema::hasTable('finance_v11_i19_manual_events')) {
            Schema::create('finance_v11_i19_manual_events', function(Blueprint $t):void {
                $t->ulid('id')->primary();
                $t->char('posting_id',26)->unique();
                $t->char('template_id',26)->nullable();
                $t->unsignedInteger('template_version')->nullable();
                $t->string('template_snapshot_sha256',64)->nullable();
                $t->string('company_code',16);
                $t->char('outlet_id',26)->nullable();
                $t->enum('marking',['MARKING','UNMARKING']);
                $t->date('business_date');
                $t->string('client_request_id',80);
                $t->char('actor_id',26)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->unique(['company_code','client_request_id'],'v11i19_req_key_uq');
                $t->index(['company_code','business_date'],'v11i19_manual_scope_idx');
                // Store the reference without an FK: I10 permits deletion of never-posted drafts; I19 retains its audit event.
                $t->foreign('template_id','v11i19_manual_template_fk')->references('id')->on('finance_v11_i19_manual_templates')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['finance_v11_i19_manual_events','finance_v11_i19_template_audits','finance_v11_i19_manual_templates'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) throw new RuntimeException('I19 rollback blocked: audit/accounting records exist. Use forward migration and GP reversal.');
        }
        Schema::dropIfExists('finance_v11_i19_manual_events');
        Schema::dropIfExists('finance_v11_i19_template_audits');
        Schema::dropIfExists('finance_v11_i19_manual_templates');
    }
};
