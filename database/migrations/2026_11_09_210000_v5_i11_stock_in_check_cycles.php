<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('wh_v13_i18_stock_in_states') || !Schema::hasTable('wh_v13_i18_stock_in_receipts')) {
            throw new \RuntimeException('Apply V13 I18 stock-in tables before ERP V5 I11.');
        }
        if (!Schema::hasColumn('wh_v13_i18_stock_in_states', 'check_cycle')) {
            Schema::table('wh_v13_i18_stock_in_states', function (Blueprint $table): void {
                $table->unsignedInteger('check_cycle')->default(1);
            });
        }
        if (!Schema::hasColumn('wh_v13_i18_stock_in_receipts', 'check_cycle')) {
            Schema::table('wh_v13_i18_stock_in_receipts', function (Blueprint $table): void {
                $table->unsignedInteger('check_cycle')->default(1);
            });
        }
    }

    public function down(): void
    {
        // Never erase cycle metadata when history exists: it would turn archived receipts active.
        if (Schema::hasTable('wh_stock_in_check_events') && DB::table('wh_stock_in_check_events')
            ->where('event_type', 'RESTART')->exists()) {
            throw new \RuntimeException('I11 Stock In already has restart audit. Do not drop check_cycle columns.');
        }
        if (Schema::hasTable('wh_v13_i18_stock_in_states')
            && Schema::hasColumn('wh_v13_i18_stock_in_states', 'check_cycle')) {
            Schema::table('wh_v13_i18_stock_in_states', fn (Blueprint $table) => $table->dropColumn('check_cycle'));
        }
        if (Schema::hasTable('wh_v13_i18_stock_in_receipts')
            && Schema::hasColumn('wh_v13_i18_stock_in_receipts', 'check_cycle')) {
            Schema::table('wh_v13_i18_stock_in_receipts', fn (Blueprint $table) => $table->dropColumn('check_cycle'));
        }
    }
};
