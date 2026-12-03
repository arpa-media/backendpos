<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['erp_ra_i20b_po_accrual_links', 'erp_ra_i20c_transfer_gp_links',
            'erp_ra_i20d_gp_links', 'erp_ra_i20e_gp_controls',
            'finance_general_postings', 'finance_general_posting_journals'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I20-F prerequisite missing: '.$table);
        }
        if (!Schema::hasTable('erp_ra_i20f_post_signoffs')) {
            Schema::create('erp_ra_i20f_post_signoffs', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16)->index();
                $t->ulid('request_id');
                $t->unsignedInteger('batch_no');
                $t->string('mode', 16);
                $t->char('evidence_sha256', 64);
                $t->longText('gp_snapshot_json');
                $t->string('controller_reference', 150);
                $t->char('uat_sha256', 64);
                $t->ulid('controller_user_id');
                $t->ulid('controller_role_id')->nullable();
                $t->timestamp('signed_at');
                $t->string('status', 18)->default('SIGNED');
                $t->ulid('posted_by_user_id')->nullable();
                $t->timestamp('posted_at')->nullable();
                $t->longText('posted_journals_json')->nullable();
                $t->ulid('reversed_by_user_id')->nullable();
                $t->timestamp('reversed_at')->nullable();
                $t->char('reversal_reason_sha256', 64)->nullable();
                $t->timestamps();
                $t->unique(['request_id','batch_no'], 'ra_i20f_req_batch_uniq');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('I20-F signoffs are accounting evidence. Rollback code only.');
    }
};
