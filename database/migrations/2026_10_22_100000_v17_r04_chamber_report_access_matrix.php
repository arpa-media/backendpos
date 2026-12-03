<?php

use App\Services\Backoffice\V17ReportRequestCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('access_portals') || !Schema::hasTable('access_menus')) {
            throw new RuntimeException('Access Matrix tables belum tersedia. Jalankan migrasi existing dahulu.');
        }
        $report = DB::table('access_portals')->where('code', 'report')->where('is_active', true)->first();
        if (!$report) {
            throw new RuntimeException('Portal report existing tidak ditemukan/aktif. R04 tidak akan membuat akses baru tanpa portal existing.');
        }
        $now = now();
        foreach (V17ReportRequestCatalog::ITEMS as $chamber => $items) {
            foreach ($items as $index => $item) {
                $code = V17ReportRequestCatalog::menuCode($chamber, $item['code']);
                $existing = DB::table('access_menus')->where('code', $code)->first();
                if ($existing) {
                    // Never reset current settings if migration/catalog was previously applied.
                    continue;
                }
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(),
                    'portal_id' => $report->id,
                    'code' => $code,
                    'name' => 'Chamber ' . ucwords(str_replace('-', ' ', $chamber)) . ' · ' . $item['name'],
                    'path' => V17ReportRequestCatalog::menuPath($chamber, $item['code']),
                    'sort_order' => 500 + array_search($chamber, array_keys(V17ReportRequestCatalog::ITEMS), true) * 20 + $index,
                    // Gateway authorization is enforced by the effective Access Matrix
                    // snapshot, not by an implicit/global Spatie permission.
                    'permission_view' => null,
                    'permission_create' => null,
                    'permission_update' => null,
                    'permission_delete' => null,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
        // CRITICAL: No role, level, user or portal permissions seeded automatically.
        // Access Matrix operator explicitly grants Report portal + each Chamber item.
    }

    public function down(): void
    {
        // Intentionally non-destructive: after production Access Matrix was
        // configured, deleting its menus on rollback would destroy user policy.
        // Explicitly retire the catalog via a separately reviewed migration.
    }
};
