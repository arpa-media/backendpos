<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_companies','finance_v11_company_coas','finance_v11_coa_import_batches'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('FZ02 membutuhkan master CoA V11: '.$table);
        }
        if (Schema::hasTable('finance_fz02_coa_create_events')) return;
        Schema::create('finance_fz02_coa_create_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('company_code',16)->index();
            $table->char('company_coa_id',26)->unique();
            $table->char('actor_user_id',26);
            $table->string('account_code',32);
            $table->char('parent_account_id',26)->nullable();
            $table->json('payload_snapshot');
            $table->timestamp('created_at');
            $table->index(['company_code','created_at'],'fz02_coa_company_created_idx');
        });
    }

    public function down(): void
    {
        // CoA master/audit history is protected. Never drop the audit while in use.
        if (Schema::hasTable('finance_fz02_coa_create_events')) {
            throw new RuntimeException('FZ02 audit rollback dilarang. Gunakan forward migration agar histori tetap utuh.');
        }
    }
};
