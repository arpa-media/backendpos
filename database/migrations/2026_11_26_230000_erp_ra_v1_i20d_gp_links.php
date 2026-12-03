<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['erp_ra_i20b_po_accrual_links','erp_ra_i20c_transfer_gp_links',
            'pur_v2_requests','finance_general_postings'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I20-D membutuhkan: '.$table);
        }
        if (!Schema::hasTable('erp_ra_i20d_gp_links')) {
            Schema::create('erp_ra_i20d_gp_links', static function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('company_code', 16)->index();
                $table->ulid('request_id');
                $table->string('leg_code', 36);
                $table->ulid('source_event_id');
                $table->ulid('general_posting_id')->unique();
                $table->char('source_sha256', 64);
                $table->char('mapping_snapshot_sha256', 64);
                $table->ulid('source_actor_user_id')->nullable();
                $table->timestamps();
                $table->unique(['request_id','leg_code'], 'ra_i20d_req_leg_uniq');
                $table->index(['company_code','request_id'], 'ra_i20d_pt_req_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('I20-D GP lineage immutable; rollback kode saja.');
    }
};
