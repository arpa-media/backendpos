<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['pur_v2_requests','pur_v2_purchase_orders','pur_v2_request_events',
            'finance_general_postings', 'finance_v11_company_coas'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I20-B prerequisite missing: '.$table);
        }
        if (!Schema::hasTable('erp_ra_i20b_po_accrual_links')) {
            Schema::create('erp_ra_i20b_po_accrual_links', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->ulid('request_id')->unique();
                $t->ulid('purchase_order_id')->unique();
                $t->ulid('issue_event_id')->unique();
                $t->string('company_code',16)->index();
                $t->ulid('general_posting_id')->unique();
                $t->char('source_snapshot_sha256',64);
                $t->char('mapping_snapshot_sha256',64);
                $t->char('source_fingerprint',64);
                $t->string('trigger_origin',32);
                $t->ulid('source_actor_user_id')->nullable();
                $t->timestamps();
                $t->index(['company_code','request_id'], 'erp_ra_i20b_pt_request_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('I20-B financial lineage is immutable: rollback code only.');
    }
};
