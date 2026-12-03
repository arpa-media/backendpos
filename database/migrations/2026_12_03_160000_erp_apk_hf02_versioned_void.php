<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('sales', 'pricing_rule_version')) {
            Schema::table('sales', fn (Blueprint $t) => $t->unsignedTinyInteger('pricing_rule_version')->nullable());
        }
        if (!Schema::hasColumn('sale_cancel_requests', 'void_financial_snapshot')) {
            Schema::table('sale_cancel_requests', fn (Blueprint $t) => $t->json('void_financial_snapshot')->nullable());
        }
    }
    public function down(): void
    {
        throw new \RuntimeException('Forward-only: removing pricing provenance or approved VOID snapshots would lose financial evidence.');
    }
};
