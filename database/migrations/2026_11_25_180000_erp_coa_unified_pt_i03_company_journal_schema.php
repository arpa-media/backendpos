<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive PT-ledger foundation. Does not alter 40GB legacy journal tables,
 * backfill history, create postings or activate a second writer.
 */
return new class extends Migration {
    private const MASTER = 'finance_v11_company_coas';
    private const ENTRIES = 'finance_pt_journal_entries';
    private const LINES = 'finance_pt_journal_lines';

    public function up(): void
    {
        foreach (['finance_companies', 'outlets', self::MASTER, 'finance_journal_entries', 'finance_journal_entry_lines'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException("PT Journal foundation requires existing {$table}; abort without journal writes.");
            }
        }

        // Small master table only. The composite unique key allows a database
        // FK to prove both the account identity and its owning company.
        if (!Schema::hasIndex(self::MASTER, 'ptj_i03_company_coa_pair_uq')) {
            Schema::table(self::MASTER, function (Blueprint $table): void {
                $table->unique(['company_code', 'id'], 'ptj_i03_company_coa_pair_uq');
            });
        }

        if (!Schema::hasTable(self::ENTRIES)) {
            Schema::create(self::ENTRIES, function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('company_code', 16);
                $table->string('journal_no', 48);
                $table->date('journal_date');
                $table->date('business_date');
                $table->char('outlet_id', 26)->nullable();
                $table->string('marking', 16)->default('MARKING');
                $table->string('source_type', 40);
                $table->char('source_id', 26)->nullable();
                $table->string('source_key', 191);
                $table->string('reference_no', 120)->nullable();
                $table->text('description')->nullable();
                $table->string('status', 16)->default('DRAFT');
                $table->decimal('total_debit', 18, 2)->default(0);
                $table->decimal('total_credit', 18, 2)->default(0);
                $table->char('reversal_of_journal_id', 26)->nullable();
                $table->char('reversal_journal_id', 26)->nullable();
                $table->timestamp('posted_at')->nullable();
                $table->char('posted_by_user_id', 26)->nullable();
                $table->char('created_by_user_id', 26)->nullable();
                $table->char('snapshot_sha256', 64)->nullable();
                $table->timestamps();

                $table->unique(['company_code', 'id'], 'ptj_i03_entry_company_id_uq');
                $table->unique(['company_code', 'journal_no'], 'ptj_i03_company_journal_no_uq');
                $table->unique(['company_code', 'source_key'], 'ptj_i03_company_source_key_uq');
                $table->index(['company_code', 'business_date', 'status'], 'ptj_i03_company_day_status_idx');
                $table->index(['source_type', 'source_id'], 'ptj_i03_source_idx');
                $table->foreign('company_code', 'ptj_i03_entry_company_fk')
                    ->references('code')->on('finance_companies')->restrictOnDelete();
                $table->foreign('outlet_id', 'ptj_i03_entry_outlet_fk')
                    ->references('id')->on('outlets')->restrictOnDelete();
            });
        }

        if (!Schema::hasTable(self::LINES)) {
            Schema::create(self::LINES, function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->char('journal_entry_id', 26);
                $table->string('company_code', 16);
                $table->char('company_coa_id', 26);
                $table->unsignedInteger('line_no');
                $table->string('account_code', 32);
                $table->string('account_name', 180);
                $table->string('account_type', 40);
                $table->string('normal_balance', 12);
                $table->text('description')->nullable();
                $table->decimal('debit', 18, 2)->default(0);
                $table->decimal('credit', 18, 2)->default(0);
                $table->timestamps();

                $table->unique(['journal_entry_id', 'line_no'], 'ptj_i03_line_no_uq');
                $table->index(['company_code', 'company_coa_id'], 'ptj_i03_line_company_coa_idx');
                $table->foreign(['company_code', 'journal_entry_id'], 'ptj_i03_line_company_entry_fk')
                    ->references(['company_code', 'id'])->on(self::ENTRIES)->restrictOnDelete();
                $table->foreign(['company_code', 'company_coa_id'], 'ptj_i03_line_company_coa_fk')
                    ->references(['company_code', 'id'])->on(self::MASTER)->restrictOnDelete();
            });
        }

        // Partial DDL must fail closed; do not mark the migration as complete
        // when a pre-existing table has been modified by another installer.
        foreach ([self::ENTRIES => ['id', 'company_code', 'status', 'source_key'],
                  self::LINES => ['id', 'company_code', 'journal_entry_id', 'company_coa_id']] as $table => $columns) {
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("PT Journal schema mismatch: {$table}.{$column} missing.");
                }
            }
        }
    }

    public function down(): void
    {
        // Forward-only: future journal references and approval evidence must
        // not disappear in a normal migrate:rollback operation.
        throw new RuntimeException('PT Journal foundation is forward-only. Do not remove ledger schema by rollback.');
    }
};
