<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('finance_reconciliations')) {
            throw new RuntimeException('FZ07 prerequisite finance_reconciliations belum dipasang.');
        }
        if (Schema::hasTable('finance_fz07_sales_evidence')) return;
        Schema::create('finance_fz07_sales_evidence', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->char('reconciliation_id',26);
            $t->char('sale_id',26);
            $t->string('sale_number',90)->nullable();
            $t->dateTime('sale_at')->nullable();
            $t->string('marking',12);
            $t->decimal('subtotal',20,2)->default(0);
            $t->decimal('service_charge_total',20,2)->default(0);
            $t->decimal('discount_total',20,2)->default(0);
            $t->decimal('tax_total',20,2)->default(0);
            $t->decimal('rounding_total',20,2)->default(0);
            $t->decimal('grand_total',20,2)->default(0);
            $t->json('payments_json');
            $t->char('source_fingerprint',64);
            $t->unsignedInteger('source_order');
            $t->timestamps();
            $t->unique(['reconciliation_id','sale_id'],'fz07_source_sale_uq');
            $t->index(['reconciliation_id','marking','source_order'],'fz07_marking_page_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('finance_fz07_sales_evidence')) {
            throw new RuntimeException('FZ07 evidence ledger tidak boleh dihapus otomatis. Audit rollback manual.');
        }
    }
};
