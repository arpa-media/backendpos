<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive, non-destructive review metadata. Existing GRs remain unchanged. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_goods_receipts', 'fnb_os_goods_receipt_items',
            'fnb_os_receiving_batches', 'fnb_os_receiving_batch_items',
            'fnb_os_gr_batches', 'fnb_os_gr_batch_items', 'fnb_os_gr_finance_outbox'] as $name) {
            if (! Schema::hasTable($name)) {
                throw new RuntimeException("V21-I07 requires {$name}. Apply baseline V20 + V21-I06 first.");
            }
        }
        $grColumns = ['reviewed_at', 'reviewed_by_user_id'];
        $missing = array_values(array_filter($grColumns,
            static fn ($column) => ! Schema::hasColumn('fnb_os_goods_receipts', $column)));
        if ($missing !== []) {
            Schema::table('fnb_os_goods_receipts', function (Blueprint $table) use ($missing): void {
                if (in_array('reviewed_at', $missing, true)) $table->timestamp('reviewed_at')->nullable();
                if (in_array('reviewed_by_user_id', $missing, true)) $table->string('reviewed_by_user_id', 36)->nullable();
            });
        }
        $itemColumns = ['review_qty_uom', 'review_unit_price_idr', 'review_adjustment_reason'];
        $missingItem = array_values(array_filter($itemColumns,
            static fn ($column) => ! Schema::hasColumn('fnb_os_goods_receipt_items', $column)));
        if ($missingItem !== []) {
            Schema::table('fnb_os_goods_receipt_items', function (Blueprint $table) use ($missingItem): void {
                if (in_array('review_qty_uom', $missingItem, true)) $table->decimal('review_qty_uom', 18, 4)->nullable();
                if (in_array('review_unit_price_idr', $missingItem, true)) $table->decimal('review_unit_price_idr', 20, 0)->nullable();
                if (in_array('review_adjustment_reason', $missingItem, true)) $table->string('review_adjustment_reason', 1000)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Keep review decisions, immutable posted stock and Finance audit snapshots.
    }
};
