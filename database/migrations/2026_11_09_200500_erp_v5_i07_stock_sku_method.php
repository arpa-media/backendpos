<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** ERP V5 I07: classification for FUTURE stock-request vs outlet-shopping recommendations. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stk_skus')) {
            throw new \RuntimeException('Migration I07 membutuhkan tabel stk_skus; periksa urutan migration.');
        }

        if (! Schema::hasColumn('stk_skus', 'method')) {
            Schema::table('stk_skus', function (Blueprint $table): void {
                $table->string('method', 2)->default('WH')->after('sku_type')->index('stk_skus_method_v5i07_idx');
            });
        }

        // Historical records remain unchanged; only NULLs are normalized.
        DB::table('stk_skus')->whereNull('method')->update(['method' => 'WH']);
    }

    public function down(): void
    {
        // Keep the classification and its references: rollback is deliberately non-destructive.
        // Restore schema manually only after data reconciliation in a maintenance window.
    }
};
