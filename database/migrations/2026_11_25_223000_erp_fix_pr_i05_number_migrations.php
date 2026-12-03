<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pur_v2_i05_number_migrations')) {
            return;
        }

        Schema::create('pur_v2_i05_number_migrations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('document_type', 2);
            $table->char('document_id', 26);
            $table->string('old_number', 64);
            $table->string('new_number', 15);
            $table->char('source_digest', 64);
            $table->char('plan_sha256', 64);
            $table->string('reviewer', 120)->nullable();
            $table->string('status', 20)->default('APPLIED');
            $table->timestamp('applied_at');
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamps();
            $table->unique(['document_type', 'document_id'], 'pur_v2_i05_document_uq');
            $table->unique('new_number', 'pur_v2_i05_new_number_uq');
            $table->index(['document_type', 'old_number', 'status'], 'pur_v2_i05_old_alias_idx');
        });
    }

    public function down(): void
    {
        // Preserve the audit trail even after rollback; never reuse allocated identifiers.
        if (Schema::hasTable('pur_v2_i05_number_migrations')
            && DB::table('pur_v2_i05_number_migrations')->exists()) {
            throw new \RuntimeException('I05: nomor historis tercatat; tabel alias/audit tidak boleh dihapus.');
        }
        Schema::dropIfExists('pur_v2_i05_number_migrations');
    }
};
