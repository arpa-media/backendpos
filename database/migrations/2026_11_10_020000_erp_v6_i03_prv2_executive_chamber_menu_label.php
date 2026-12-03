<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** ERP V6 I03: Access Matrix existing global permission is reused per chamber. */
return new class extends Migration
{
    public function up(): void
    {
        // Do not add grants, change menu ID/path, or overwrite custom labels.
        if (!Schema::hasTable('access_menus')) return;
        DB::table('access_menus')
            ->where('code', 'pur-v2-approval-executive')
            ->where('name', 'Persetujuan Dana · Executive Chamber')
            ->update([
                'name' => 'Persetujuan Dana · Executive per Chamber (sesuai Level)',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Intentionally no rollback to preserve operator-edited metadata/grants.
    }
};
