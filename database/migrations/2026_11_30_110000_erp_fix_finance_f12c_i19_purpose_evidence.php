<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive audit classification for native V11 manual/tax/operational GP drafts. */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('finance_v11_i19_manual_events'))
            throw new RuntimeException('F12-C membutuhkan migration I19 Manual Events.');

        $columns = [
            'purpose' => fn(Blueprint $t) => $t->string('purpose', 20)->default('MANUAL'),
            'tax_type' => fn(Blueprint $t) => $t->string('tax_type', 30)->nullable(),
            'tax_period' => fn(Blueprint $t) => $t->string('tax_period', 7)->nullable(),
            'reference_no' => fn(Blueprint $t) => $t->string('reference_no', 120)->nullable(),
            'document_checked' => fn(Blueprint $t) => $t->boolean('document_checked')->default(false),
        ];
        foreach ($columns as $name => $add) {
            if (!Schema::hasColumn('finance_v11_i19_manual_events',$name)) {
                Schema::table('finance_v11_i19_manual_events', fn(Blueprint $table) => $add($table));
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('F12-C forward-only: histori klasifikasi jurnal tidak boleh dihapus.');
    }
};
