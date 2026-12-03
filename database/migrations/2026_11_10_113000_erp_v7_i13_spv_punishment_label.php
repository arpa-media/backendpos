<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('access_menus')) {
            throw new RuntimeException('I13 membutuhkan katalog Access Matrix (access_menus).');
        }
        // Rename-only: preserve menu id, all permissions, all role/level assignments and histories.
        DB::table('access_menus')
            ->where('code', 'spv-i10-punishment')
            ->where('path', '/spv/hr-punishment')
            ->where('name', 'Pelanggaran dan Surat Peringatan')
            ->update(['name' => 'Punishment', 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Non-destructive rollback: do not revert a label that an admin may have customized.
    }
};
