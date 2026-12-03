<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['erp_ra_i11_hf05_gp_links', 'pur_v2_i12_completions', 'finance_general_postings'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('HF06A prerequisite missing: '.$table);
        }
        if (!Schema::hasTable('erp_ra_i11_hf06a_gp_links')) {
            Schema::create('erp_ra_i11_hf06a_gp_links', static function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('request_id');
                $table->ulid('completion_id');
                $table->string('company_code', 16);
                $table->string('leg_code', 40);
                $table->ulid('general_posting_id')->unique();
                $table->char('completion_sha256', 64);
                $table->char('source_fingerprint', 64);
                $table->char('template_sha256', 64);
                $table->ulid('acknowledged_by_user_id');
                $table->timestamps();
                $table->unique(['request_id', 'leg_code'], 'ra11hf06a_request_leg_uq');
                $table->index(['company_code', 'request_id'], 'ra11hf06a_company_request_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Accounting lineage retained; do not drop HF06A financial links.');
    }
};
