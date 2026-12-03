<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** V21-I03: additive per-outlet per-business-day OSR numbering lock. */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('outlets') || ! Schema::hasTable('fnb_os_requests')) {
            throw new RuntimeException('V21-I03 requires outlets and V20 Outlet Shopping requests.');
        }
        if (! Schema::hasTable('fnb_os_req_sequences')) {
            Schema::create('fnb_os_req_sequences', function (Blueprint $table): void {
                $table->string('outlet_id', 36);
                $table->date('business_date');
                $table->unsignedInteger('last_number')->default(0);
                $table->timestamps();
                $table->primary(['outlet_id', 'business_date'], 'fnb_os_req_seq_pk');
            });
        }
    }

    public function down(): void
    {
        // Keep counters to avoid reusing a document number if code is rolled back
        // and the migration is later applied again. No transaction history drop.
    }
};
