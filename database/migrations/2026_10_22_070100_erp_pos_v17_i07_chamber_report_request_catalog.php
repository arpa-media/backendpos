<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Additive: each Chamber has its own Access Matrix portal/menu rows; no automatic grants. */
return new class extends Migration {
    private const MAP = [
        'OPERASIONAL' => ['report-overhandle' => 'report', 'report-kpi-squad' => 'report'],
        'HUMAN_RESOURCE' => ['report-kpi-squad' => 'report'],
        'FINANCE' => ['report-expense-request' => 'request', 'report-fund-requests' => 'request'],
        'GENERAL_AFFAIR' => ['report-ga-ticketing-request' => 'request', 'report-ga-cctv-request' => 'request', 'report-fund-requests' => 'request'],
        'PURCHASING' => ['report-fund-requests' => 'request'],
        'BRAND' => [],
        'EXECUTIVE' => ['report-overhandle' => 'report', 'report-fund-requests' => 'request'],
    ];
    private const LABELS = [
        'OPERASIONAL' => 'Operasional', 'HUMAN_RESOURCE' => 'Human Resources',
        'FINANCE' => 'Finance', 'GENERAL_AFFAIR' => 'General Affair',
        'PURCHASING' => 'Purchasing & Procurement', 'BRAND' => 'Brand', 'EXECUTIVE' => 'Executive',
    ];
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions', 'v17_chambers',
            'v17_user_company_memberships', 'v17_user_company_chambers'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("V17-I07 requires {$table}; install I01–I06 first.");
        }
        if (!DB::table('access_menus')->where('code', 'v17-chamber-portals')->exists()) {
            throw new RuntimeException('V17-I06 access catalog missing.');
        }
        if (!Schema::hasTable('v17_chamber_report_request_items')) {
            Schema::create('v17_chamber_report_request_items', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('chamber_code', 40);
                $table->string('source_menu_code', 120);
                $table->string('chamber_menu_code', 160)->unique();
                $table->string('kind', 12);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['chamber_code', 'source_menu_code'], 'v17_i07_chamber_source_unique');
                $table->index(['chamber_code', 'is_active'], 'v17_i07_chamber_active_idx');
            });
        }
        $now = now();
        foreach (self::MAP as $chamber => $sources) {
            $slug = strtolower(str_replace('_', '-', $chamber));
            $portalCode = 'v17-report-'.$slug;
            $portal = DB::table('access_portals')->where('code', $portalCode)->first();
            $portalId = (string) ($portal?->id ?? Str::ulid());
            if (!$portal) {
                DB::table('access_portals')->insert([
                    'id' => $portalId, 'code' => $portalCode,
                    'name' => 'Report & Request · '.self::LABELS[$chamber],
                    'description' => 'V17 TKJ Chamber report/request; requires company/chamber assignment and underlying report access.',
                    'sort_order' => 985, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            foreach ($sources as $sourceCode => $kind) {
                $source = DB::table('access_menus')->where('code', $sourceCode)->where('is_active', true)->first();
                // Never invent a report route or grant access to a missing legacy module.
                // Deployments without optional GA modules can add them via a later additive migration.
                if (!$source || !$source->path || !str_starts_with((string)$source->path, '/report/')) continue;
                $menuCode = 'v17-rr-'.$slug.'-'.$sourceCode;
                $permission = 'v17.report_request.'.$slug.'.'.str_replace('-', '_', $sourceCode).'.view';
                if (!DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert([
                        'name' => $permission, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                if (!DB::table('access_menus')->where('code', $menuCode)->exists()) {
                    DB::table('access_menus')->insert([
                        'id' => (string)Str::ulid(), 'portal_id' => $portalId, 'code' => $menuCode,
                        'name' => $source->name, 'path' => '/backoffice/report-request/'.$chamber,
                        'sort_order' => 100, 'permission_view' => $permission,
                        'permission_create' => null, 'permission_update' => null,
                        'permission_delete' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                DB::table('v17_chamber_report_request_items')->updateOrInsert(
                    ['chamber_code' => $chamber, 'source_menu_code' => $sourceCode],
                    ['id' => (string) (DB::table('v17_chamber_report_request_items')
                        ->where('chamber_code', $chamber)->where('source_menu_code', $sourceCode)->value('id') ?? Str::ulid()),
                     'chamber_menu_code' => $menuCode, 'kind' => $kind, 'is_active' => true,
                     'created_at' => $now, 'updated_at' => $now]
                );
            }
        }
        // Do NOT rename the legacy portal in DB: stakeholder/observer must retain their UI.
    }
    public function down(): void
    {
        // Expand-only. Existing Access Matrix decisions/rows are kept on code rollback.
    }
};
