<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        if (! Schema::hasTable('wh_v3_goods_receipts') || ! Schema::hasTable('wh_v3_goods_receipt_items')) {
            throw new RuntimeException('Warehouse Logistics V3 tables not found; apply original migrations first.');
        }
        if (! Schema::hasColumn('wh_v3_goods_receipts', 'v5_i13_receive_cycle')) {
            Schema::table('wh_v3_goods_receipts', fn (Blueprint $table) => $table->unsignedInteger('v5_i13_receive_cycle')->default(0));
        }
        if (! Schema::hasColumn('wh_v3_goods_receipt_items', 'v5_i13_movement_line_id')) {
            Schema::table('wh_v3_goods_receipt_items', fn (Blueprint $table) => $table->ulid('v5_i13_movement_line_id')->nullable());
        }
    }
    // Retain migration fields and revision ids after live restart events; rollback by forward fix.
    public function down(): void {}
};
