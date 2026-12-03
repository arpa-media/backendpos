<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_v11_company_coas','finance_v11_i10_coa_gl_bridges','finance_general_postings',
            'finance_expense_report_items','finance_expense_reports','finance_outlet_cash_entries_i20',
            'finance_petty_cash_balance_requests_i18'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I18 requires existing table: '.$table);
        }
        if (!Schema::hasTable('finance_v11_i18_maps')) {
            Schema::create('finance_v11_i18_maps', function(Blueprint $t): void {
                $t->ulid('id')->primary(); $t->char('mapping_key',64)->unique('i18_map_key_uq');
                $t->string('company_code',12); $t->string('outlet_id',36); $t->string('role',24);
                $t->string('v11_coa_id',36); $t->boolean('is_active')->default(true);
                $t->string('updated_by_user_id',36)->nullable(); $t->timestamps();
                $t->index(['company_code','outlet_id','role'],'i18_map_scope_idx');
            });
        }
        if (!Schema::hasTable('finance_v11_i18_events')) {
            Schema::create('finance_v11_i18_events', function(Blueprint $t): void {
                $t->ulid('id')->primary(); $t->string('source_type',16); $t->string('reference_id',36);
                $t->char('event_key',64)->unique('i18_event_key_uq');
                $t->string('company_code',12); $t->string('outlet_id',36); $t->date('business_date');
                $t->decimal('amount',18,2); $t->string('marking',16)->default('MARKING');
                $t->string('status',20)->default('DRAFT'); $t->char('source_fingerprint',64);
                $t->json('source_snapshot'); $t->string('expense_coa_id',36)->nullable();
                $t->string('bank_reference',120)->nullable(); $t->string('evidence_path',320);
                $t->char('evidence_sha256',64); $t->text('review_reason');
                $t->string('general_posting_id',36)->nullable()->unique('i18_gp_uq');
                $t->string('posted_journal_id',36)->nullable(); $t->string('reversal_journal_id',36)->nullable();
                $t->string('created_by_user_id',36)->nullable(); $t->timestamps();
                $t->index(['source_type','reference_id','status'],'i18_source_guard_idx');
                $t->index(['company_code','outlet_id','business_date'],'i18_scope_date_idx');
            });
        }
        if (!Schema::hasTable('finance_v11_i18_cash_counts')) {
            Schema::create('finance_v11_i18_cash_counts', function(Blueprint $t): void {
                $t->ulid('id')->primary(); $t->string('company_code',12); $t->string('outlet_id',36);
                $t->date('business_date'); $t->decimal('physical_cash',18,2);
                $t->decimal('operational_balance',18,2); $t->decimal('difference',18,2);
                $t->text('review_note'); $t->string('created_by_user_id',36)->nullable(); $t->timestamps();
                $t->index(['company_code','outlet_id','business_date'],'i18_cash_count_idx');
            });
        }
    }
    public function down(): void
    {
        throw new RuntimeException('Do not drop I18 financial journals, cash counts, or mappings. Preserve audit history.');
    }
};
