<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wh_v3_logistics_prepare_items')) {
            throw new RuntimeException('I12 requires Warehouse V3 prepare items baseline migration.');
        }
        if (! Schema::hasColumn('wh_v3_logistics_prepare_items','checker_ready_at')) {
            Schema::table('wh_v3_logistics_prepare_items', fn (Blueprint $t) => $t->timestamp('checker_ready_at')->nullable());
        }
        if (! Schema::hasColumn('wh_v3_logistics_prepare_items','checker_ready_by_user_id')) {
            Schema::table('wh_v3_logistics_prepare_items', fn (Blueprint $t) => $t->ulid('checker_ready_by_user_id')->nullable());
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('wh_v3_logistics_prepare_items')) return;
        if (Schema::hasColumn('wh_v3_logistics_prepare_items','checker_ready_at')) {
            if (DB::table('wh_v3_logistics_prepare_items')->whereNotNull('checker_ready_at')->exists()) {
                throw new RuntimeException('I12 rollback blocked: Ready evidence exists. Use forward fix, not destructive rollback.');
            }
        }
        Schema::table('wh_v3_logistics_prepare_items', function (Blueprint $t): void {
            if (Schema::hasColumn('wh_v3_logistics_prepare_items','checker_ready_at')) $t->dropColumn('checker_ready_at');
            if (Schema::hasColumn('wh_v3_logistics_prepare_items','checker_ready_by_user_id')) $t->dropColumn('checker_ready_by_user_id');
        });
    }
};
