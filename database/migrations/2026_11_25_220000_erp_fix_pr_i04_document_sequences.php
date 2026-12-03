<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('pur_v2_document_sequences')) {
            throw new RuntimeException('I04: tabel sequence sudah ada sebelum migration terdaftar; periksa ownership dan hentikan migrasi.');
        }
        Schema::create('pur_v2_document_sequences', function (Blueprint $table): void {
            $table->char('document_prefix', 3);
            $table->char('business_date', 6);
            $table->char('kind_code', 2);
            $table->char('chamber_digit', 1);
            $table->unsignedSmallInteger('last_counter');
            $table->timestamps();
            $table->primary(['document_prefix', 'business_date', 'kind_code', 'chamber_digit'], 'pur_v2_doc_seq_pk');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('pur_v2_document_sequences')) return;
        if (DB::table('pur_v2_document_sequences')->exists()) {
            throw new RuntimeException('I04: counter sudah digunakan. Tidak boleh DROP sequence atau menggunakan ulang nomor.');
        }
        Schema::drop('pur_v2_document_sequences');
    }
};
