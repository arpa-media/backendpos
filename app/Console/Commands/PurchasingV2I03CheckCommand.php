<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** I03 read-only diagnostics. Never migrates, grants, or adjusts user permissions. */
final class PurchasingV2I03CheckCommand extends Command
{
    protected $signature = 'purchasing:v2-i03-check {--strict : Return failure on missing prerequisites} {--json : Print JSON}';
    protected $description = 'Audit the Purchasing V2 I03 Spatie and Access Matrix catalog (read-only)';

    public function handle(): int
    {
        $missing = [];
        $unexpected = [];
        $counts = [];
        try {
            foreach (['permissions', 'access_portals', 'access_menus', 'access_levels',
                'access_role_menu_permissions', 'access_role_portal_permissions',
                'v17_user_company_memberships', 'v17_user_company_chambers',
                'v17_company_chamber_executives', 'pur_v2_requests', 'pur_v2_request_events'] as $table) {
                if (!Schema::hasTable($table)) $missing[] = 'table:' . $table;
            }
            if ($missing === []) {
                $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)->first();
                if (!$portal || !$portal->is_active) {
                    $missing[] = 'portal:' . Catalog::PORTAL_CODE;
                }
                foreach (['REVIEWER', 'APPROVER'] as $level) {
                    if (!DB::table('access_levels')->where('code', $level)->where('is_active', true)->exists()) {
                        $missing[] = 'level:' . $level;
                    }
                }
                foreach (Catalog::permissions() as $permission) {
                    if (!DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                        $missing[] = 'permission:' . $permission;
                    }
                }
                foreach (Catalog::menus() as $menu) {
                    $actual = DB::table('access_menus')->where('code', $menu['code'])->first();
                    if (!$actual || !$actual->is_active) {
                        $missing[] = 'menu:' . $menu['code'];
                        continue;
                    }
                    if (!$portal || (string) $actual->portal_id !== (string) $portal->id) {
                        $unexpected[] = 'portal_mismatch:' . $menu['code'];
                    }
                    foreach (['permission_view', 'permission_create', 'permission_update', 'permission_delete'] as $key) {
                        if (($actual->{$key} ?? null) !== $menu[$key]) $unexpected[] = 'permission_mismatch:' . $menu['code'] . ':' . $key;
                    }
                }
                $codes = array_keys(Catalog::menus());
                $counts = [
                    'catalog_permissions' => count(Catalog::permissions()),
                    'catalog_menus' => count(Catalog::menus()),
                    'chamber_menus' => count(Catalog::CHAMBERS),
                    'role_menu_rows_configured' => (int) DB::table('access_role_menu_permissions as mp')
                        ->join('access_menus as m', 'm.id', '=', 'mp.menu_id')
                        ->whereIn('m.code', $codes)->count(),
                ];
            }
        } catch (Throwable $e) {
            $unexpected[] = 'db_error:' . $e->getMessage();
        }
        $ready = $missing === [] && $unexpected === [];
        $result = [
            'iteration' => 'I03', 'access_catalog_ready' => $ready,
            'missing' => $missing, 'unexpected' => $unexpected, 'counts' => $counts,
            'v2_enabled' => config('purchasing_v2.enabled', false) === true,
            'v2_writes_enabled' => config('purchasing_v2.writes_enabled', false) === true,
            'no_default_grants_by_i03' => true, 'read_only' => true,
        ];
        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info('Purchasing V2 I03 Access Matrix: ' . ($ready ? 'READY' : 'NOT READY'));
            foreach ($missing as $problem) $this->warn('Missing: ' . $problem);
            foreach ($unexpected as $problem) $this->warn('Mismatch: ' . $problem);
            foreach ($counts as $name => $count) $this->line($name . ': ' . $count);
            $this->line('Writes enabled: ' . ($result['v2_writes_enabled'] ? 'YES' : 'NO'));
        }
        return ($ready || !$this->option('strict')) ? self::SUCCESS : self::FAILURE;
    }
}
