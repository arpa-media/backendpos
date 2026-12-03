<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('sales','pricing_rule_version') || !Schema::hasColumn('sale_cancel_requests','void_financial_snapshot')) {
            throw new \RuntimeException('HF02 migration required before HF03.');
        }
        if (!Schema::hasColumn('sales','original_paid_pricing_snapshot')) {
            Schema::table('sales', fn (Blueprint $t) => $t->json('original_paid_pricing_snapshot')->nullable());
        }
    }
    public function down(): void
    {
        throw new \RuntimeException('Forward-only: original paid basis is financial evidence.');
    }
};
