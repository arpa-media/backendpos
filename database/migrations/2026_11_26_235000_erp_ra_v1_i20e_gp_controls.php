<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['erp_ra_i20b_po_accrual_links','erp_ra_i20c_transfer_gp_links',
            'erp_ra_i20d_gp_links','finance_general_postings'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I20-E requires I20-B/C/D migration: '.$table);
        }
        if (!Schema::hasTable('erp_ra_i20e_gp_controls')) {
            Schema::create('erp_ra_i20e_gp_controls', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->ulid('general_posting_id')->unique();
                $t->ulid('request_id')->index();
                $t->string('company_code', 16)->index();
                $t->string('control_status', 16)->default('ACTIVE');
                $t->unsignedInteger('version')->default(0);
                $t->json('history');
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('I20-E control history is immutable; rollback code only.');
    }
};
