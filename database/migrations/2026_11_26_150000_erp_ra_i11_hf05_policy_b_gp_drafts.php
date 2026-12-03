<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['pur_v2_requests', 'pur_v2_i12_completions', 'finance_general_postings', 'users'] as $required) {
            if (!Schema::hasTable($required)) throw new RuntimeException('HF05 prerequisite missing: '.$required);
        }
        if (!Schema::hasTable('erp_ra_i11_hf05_gp_links')) {
            Schema::create('erp_ra_i11_hf05_gp_links', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->ulid('request_id');
                $t->ulid('completion_id');
                $t->string('company_code', 16);
                $t->string('leg_code', 32);
                $t->ulid('general_posting_id')->unique();
                $t->char('completion_sha256', 64);
                $t->char('source_fingerprint', 64);
                $t->char('template_sha256', 64);
                $t->ulid('acknowledged_by_user_id');
                $t->timestamp('acknowledged_at');
                $t->timestamps();
                $t->unique(['request_id', 'leg_code'], 'ra11hf05_request_leg_uq');
                $t->index(['company_code', 'request_id'], 'ra11hf05_company_request_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('HF05 financial draft lineage must be preserved. Roll back code only.');
    }
};
