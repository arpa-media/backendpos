<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ERP-RA-V1-I04. Additive only: NPWP encrypted at the application layer;
 * one masked suffix and free-text vendor classification notes. Existing vendor,
 * bank and audit data remains untouched. No auto-grants or legacy table changes.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('pd_v2_vendors')
            || !Schema::hasTable('pd_v2_vendor_events')
            || !Schema::hasColumn('pd_v2_vendors', 'bank_account_ciphertext')
            || !Schema::hasColumn('pd_v2_vendors', 'version')) {
            throw new RuntimeException('I04 memerlukan master Vendor Global I03 lengkap; SAFE STOP.');
        }
        foreach (['npwp_ciphertext', 'npwp_last4', 'notes'] as $column) {
            if (Schema::hasColumn('pd_v2_vendors', $column)) {
                throw new RuntimeException("I04 kolom {$column} sudah ada; periksa konflik schema; SAFE STOP.");
            }
        }
        Schema::table('pd_v2_vendors', static function (Blueprint $table): void {
            $table->text('npwp_ciphertext')->nullable();
            $table->char('npwp_last4', 4)->nullable();
            $table->text('notes')->nullable();
        });
    }

    public function down(): void
    {
        // Retain encrypted tax identifiers, notes and audit history on rollback.
        // Code rollback is guarded separately; no destructive DDL is automatic.
    }
};
