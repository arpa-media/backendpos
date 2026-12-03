<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retire the three V17 access-matrix navigation entries, never their data.
 * Preserve historical role grants, PT memberships, company/outlet mappings,
 * audit logs and the separately authorized ERP V7 PRv2 per-chamber menus.
 * Idempotent: safe to re-run and safe when one/some retired entries are absent.
 */
return new class extends Migration
{
    private const RETIRED_CODES = [
        'v17-chamber-assignment',
        'v17-chamber-approval',
        'v17-executive-hierarchy',
    ];

    public function up(): void
    {
        if (!Schema::hasTable('access_menus')) {
            throw new RuntimeException('I09 memerlukan tabel access_menus. Jalankan migrasi Access Matrix terlebih dahulu.');
        }
        DB::table('access_menus')->whereIn('code', self::RETIRED_CODES)
            ->update(['is_active' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Safety: never silently reactivate retired V17 hierarchy controls
        // during a deploy rollback. Explicit restoration requires review.
    }
};
