<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Opt-in auto-post; historical Finance records and COA mapping remain intact. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_finance_account_mappings', 'fnb_os_po_finance_outbox',
            'fnb_os_gr_finance_outbox', 'fnb_os_purchase_orders', 'fnb_os_goods_receipts'] as $name) {
            if (! Schema::hasTable($name)) {
                throw new RuntimeException("V21-I08 requires {$name}; apply Finance V20-I10 and V21-I06/I07 first.");
            }
        }
        if (! Schema::hasColumn('fnb_os_finance_account_mappings', 'auto_post_on_transition')) {
            Schema::table('fnb_os_finance_account_mappings', function (Blueprint $table): void {
                $table->boolean('auto_post_on_transition')->default(false);
            });
        }
    }

    public function down(): void
    {
        // Never drop a user's Finance auto-post choice or finance audit history.
    }
};
