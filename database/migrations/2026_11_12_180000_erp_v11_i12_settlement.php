
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {

    public function up(): void
    {
        $dependencies = [
            'finance_v11_i11_sales_recon_links',
            'finance_v11_coa_mappings',
            'finance_v11_i10_coa_gl_bridges',
            'finance_general_postings',
            'finance_reconciliation_payment_allocations',
            'finance_settlement_mappings',
        ];

        foreach ($dependencies as $name) {
            if (!Schema::hasTable($name)) {
                throw new \RuntimeException(
                    "ERP V11 I12 needs {$name}; apply I08-I11 and legacy Settlement migrations first."
                );
            }
        }

        // ===========================================
        // 1. SETTLEMENT MASTER
        // ===========================================

        if (!Schema::hasTable('finance_v11_i12_settlements')) {
            Schema::create('finance_v11_i12_settlements', function (Blueprint $t): void {
                $t->ulid('id')->primary();

                $t->char('general_posting_id', 26)
                    ->nullable()
                    ->unique('f11i12_gp_unique');

                $t->string('company_code', 16)
                    ->index('f11i12_company_idx');

                $t->char('outlet_id', 26)
                    ->index('f11i12_outlet_idx');

                $t->char('payment_method_id', 26)
                    ->index('f11i12_payment_idx');

                $t->string('marking', 16)
                    ->index('f11i12_marking_idx');

                $t->date('settlement_date')
                    ->index('f11i12_date_idx');

                $t->date('latest_business_date');

                $t->string('status', 16)
                    ->default('DRAFT')
                    ->index('f11i12_status_idx');

                $t->decimal('gross_amount', 18, 2);
                $t->decimal('bank_amount', 18, 2);
                $t->decimal('mdr_amount', 18, 2)->default(0);
                $t->decimal('admin_amount', 18, 2)->default(0);

                $t->string('bank_reference', 140)->nullable();
                $t->string('attachment_path', 255)->nullable();
                $t->text('note')->nullable();

                $t->char('posted_journal_id', 26)
                    ->nullable()
                    ->index('f11i12_posted_idx');

                $t->char('reversal_journal_id', 26)
                    ->nullable()
                    ->index('f11i12_reversal_idx');

                $t->char('created_by_user_id', 26)->nullable();
                $t->char('updated_by_user_id', 26)->nullable();

                $t->timestamps();

                $t->index(
                    ['company_code', 'outlet_id', 'status', 'settlement_date'],
                    'f11i12_scope_status_idx'
                );

                $t->foreign('general_posting_id', 'f11i12_gp_fk')
                    ->references('id')
                    ->on('finance_general_postings')
                    ->nullOnDelete();
            });
        }

        // ===========================================
        // 2. SETTLEMENT ALLOCATIONS
        // ===========================================

        $table = 'finance_v11_i12_settlement_allocations';

        if (!Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $t): void {
                $t->ulid('id')->primary();

                $t->char('settlement_id', 26)
                    ->index('f11i12_alloc_settlement_idx');

                $t->char('reconciliation_id', 26)
                    ->index('f11i12_alloc_recon_idx');

                // No automatic index here.
                // Covered by f11i12_alloc_lookup_idx.
                $t->char('reconciliation_allocation_id', 26);

                $t->unsignedInteger('reconciliation_version');

                $t->char('source_journal_id', 26);
                $t->char('receivable_coa_id', 26);

                $t->date('business_date');
                $t->decimal('gross_amount', 18, 2);

                $t->timestamps();

                $t->unique(
                    ['settlement_id', 'reconciliation_allocation_id'],
                    'f11i12_batch_alloc_uq'
                );

                $t->index(
                    ['reconciliation_allocation_id', 'settlement_id'],
                    'f11i12_alloc_lookup_idx'
                );

                $t->foreign(
                    'settlement_id',
                    'f11i12_alloc_batch_fk'
                )
                    ->references('id')
                    ->on('finance_v11_i12_settlements')
                    ->restrictOnDelete();
            });
        }

        // ===========================================
        // 3. RECOVER PARTIAL MYSQL MIGRATION
        // ===========================================

        // MySQL may retain a table created before
        // an index creation failed. Repair missing
        // indexes without dropping existing data.

        if (!Schema::hasIndex($table, ['settlement_id'])) {
            Schema::table($table, function (Blueprint $t): void {
                $t->index(
                    'settlement_id',
                    'f11i12_alloc_settlement_idx'
                );
            });
        }

        if (!Schema::hasIndex($table, ['reconciliation_id'])) {
            Schema::table($table, function (Blueprint $t): void {
                $t->index(
                    'reconciliation_id',
                    'f11i12_alloc_recon_idx'
                );
            });
        }

        if (!Schema::hasIndex(
            $table,
            ['settlement_id', 'reconciliation_allocation_id'],
            'unique'
        )) {
            Schema::table($table, function (Blueprint $t): void {
                $t->unique(
                    ['settlement_id', 'reconciliation_allocation_id'],
                    'f11i12_batch_alloc_uq'
                );
            });
        }

        if (!Schema::hasIndex(
            $table,
            ['reconciliation_allocation_id', 'settlement_id']
        )) {
            Schema::table($table, function (Blueprint $t): void {
                $t->index(
                    ['reconciliation_allocation_id', 'settlement_id'],
                    'f11i12_alloc_lookup_idx'
                );
            });
        }

        // Recover missing foreign key.
        $hasForeignKey = false;

        foreach (Schema::getForeignKeys($table) as $fk) {
            if (($fk['name'] ?? '') === 'f11i12_alloc_batch_fk') {
                $hasForeignKey = true;
                break;
            }
        }

        if (!$hasForeignKey) {
            Schema::table($table, function (Blueprint $t): void {
                $t->foreign(
                    'settlement_id',
                    'f11i12_alloc_batch_fk'
                )
                    ->references('id')
                    ->on('finance_v11_i12_settlements')
                    ->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        // Audit-retained migration.
        // Never destroy settlement GL lineage via rollback.

        throw new \RuntimeException(
            'ERP V11 I12 migration is audit-retained. Reverse data with accounting workflows.'
        );
    }
};
