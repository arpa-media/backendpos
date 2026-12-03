<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['erp_ra_i11_hf05_gp_links', 'erp_ra_i11_hf06a_gp_links',
            'pur_v2_requests', 'finance_general_postings', 'users'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('HF06B prerequisite missing: '.$table);
        }
        if (!Schema::hasTable('erp_ra_i11_hf06b_signoffs')) {
            Schema::create('erp_ra_i11_hf06b_signoffs', static function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('request_id')->unique();
                $table->string('company_code', 16);
                $table->string('flavor', 12);
                $table->char('evidence_sha256', 64);
                $table->longText('gp_snapshot_json');
                $table->string('controller_reference', 120);
                $table->ulid('controller_user_id');
                $table->timestamp('signed_at');
                $table->string('status', 16)->default('SIGNED');
                $table->ulid('posted_by_user_id')->nullable();
                $table->timestamp('posted_at')->nullable();
                $table->timestamps();
                $table->index(['company_code', 'status'], 'ra11hf06b_pt_status_idx');
            });
        }
    }

    // A ledger sign-off is an audit record. Never drop it on rollback.
    public function down(): void
    {
        throw new RuntimeException('HF06B finance sign-offs must be retained. Code rollback only.');
    }
};
