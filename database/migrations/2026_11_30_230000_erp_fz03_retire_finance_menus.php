<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** FZ03: retire only the three requested Finance menu catalog rows. */
return new class extends Migration {
    private const PATHS = [
        '/finance/treasury-coa-mapping',
        '/finance/report-coa-pt-parity',
        '/finance/report-reader-cutover',
    ];
    private const CODES = [
        'erp-ra-v1-i06-treasury-coa-mapping',
        'finance-i16-coa-parity',
        'finance-i17-reader-cutover',
    ];

    public function up(): void
    {
        if (!Schema::hasTable('access_menus')) return;
        // Preserve grants, audit and global Spatie permissions: inactive menu
        // records disappear from both Access Matrix catalog and user snapshots.
        DB::table('access_menus')->where('is_active',true)->where(function ($q): void {
            $q->whereIn('code',self::CODES)->orWhereIn('path',self::PATHS);
        })->update(['is_active'=>false,'updated_at'=>now()]);
    }

    public function down(): void
    {
        // Explicit retirement is deliberate; rollback must not recreate access.
        // A future authorized forward migration may reactivate reviewed menus.
    }
};
