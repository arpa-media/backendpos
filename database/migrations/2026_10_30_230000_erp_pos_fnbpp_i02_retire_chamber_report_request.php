<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FnBPP-I02: retire only the dedicated V17 Chamber Report & Request
 * launchers. Retain grants, rows, permissions and audit history for traceability.
 * Shared Report, ordinary requests, and business portals remain unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('access_portals') || !Schema::hasTable('access_menus')) {
            throw new RuntimeException('Access Matrix belum tersedia; jalankan migrasi V17 sebelumnya.');
        }

        $now = now();
        $dedicatedPortalIds = DB::table('access_portals')
            ->where('code', 'like', 'v17-report-%')->pluck('id');

        // Both the V17-R04 v17rr-* and V17-I07 v17-rr-* catalogs.
        // Subquery also handles future dedicated menus under the same portals.
        DB::table('access_menus')
            ->where(function ($query) use ($dedicatedPortalIds) {
                $query->where('code', 'like', 'v17rr-%')
                    ->orWhere('code', 'like', 'v17-rr-%');
                if ($dedicatedPortalIds->isNotEmpty()) {
                    $query->orWhereIn('portal_id', $dedicatedPortalIds->all());
                }
            })
            ->where('is_active', true)
            ->update(['is_active' => false, 'updated_at' => $now]);

        if ($dedicatedPortalIds->isNotEmpty()) {
            DB::table('access_portals')->whereIn('id', $dedicatedPortalIds->all())
                ->where('is_active', true)
                ->update(['is_active' => false, 'updated_at' => $now]);
        }

        if (Schema::hasTable('v17_chamber_report_request_items')) {
            DB::table('v17_chamber_report_request_items')->where('is_active', true)
                ->update(['is_active' => false, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        // Intentionally no-op. Never reactivate Access Matrix grants on rollback.
    }
};
