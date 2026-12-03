<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_pd_v2_policy_b_maps', 'finance_v11_company_coas', 'users'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I14-B prerequisite missing: '.$table);
        }
        if (!Schema::hasTable('erp_ra_i14b_consumer_cutovers')) {
            Schema::create('erp_ra_i14b_consumer_cutovers', static function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->char('scope_hash', 64)->unique();
                $table->string('company_code', 16)->index();
                $table->string('process_code', 40);
                $table->char('outlet_id', 26)->nullable()->index();
                $table->string('status', 16)->index();
                $table->char('scope_snapshot_sha256', 64);
                $table->json('role_snapshot');
                $table->string('evidence_reference', 120);
                $table->char('prepared_by_user_id', 26);
                $table->char('approved_by_user_id', 26)->nullable();
                $table->timestamp('prepared_at');
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('disabled_at')->nullable();
                $table->timestamps();
                $table->index(['company_code', 'process_code', 'status'], 'ra_i14b_cutover_lookup_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('I14-B approval evidence is retained. Disable scopes and preserve the table.');
    }
};
