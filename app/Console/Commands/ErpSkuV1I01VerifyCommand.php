<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Read-only installation check. Does not reconcile or grant permissions.
 */
final class ErpSkuV1I01VerifyCommand extends Command
{
    protected $signature = 'erp-sku:i01-verify';

    protected $description = 'Read-only ERP-SKU-V1 I01 category, route and Matrix verification.';

    public function handle(): int
    {
        try {
            foreach (['access_portals', 'access_menus', 'stk_categories', 'permissions'] as $required) {
                if (! Schema::hasTable($required)) {
                    return $this->reportI01(false, ['missing_table' => $required]);
                }
            }

            $portal = DB::table('access_portals')->where('code', 'cogs')->first();
            $menu = DB::table('access_menus')->where('code', 'cogs-uom-conversion')->first();
            $category = DB::table('stk_categories')->whereRaw('LOWER(code) = ?', ['kol-bar'])->first();
            $permissions = collect(['view', 'create', 'update', 'delete'])
                ->map(fn (string $action) => 'cogs.uom_conversion.'.$action)->all();

            $checks = [
                'cogs_portal_active' => $portal && (bool) $portal->is_active,
                'uom_menu_in_cogs' => $portal && $menu
                    && (string) $menu->portal_id === (string) $portal->id
                    && (string) $menu->path === '/portal/cogs/uom-conversions'
                    && (bool) $menu->is_active,
                'uom_permission_contract' => $menu
                    && (string) $menu->permission_view === $permissions[0]
                    && (string) $menu->permission_create === $permissions[1]
                    && (string) $menu->permission_update === $permissions[2]
                    && (string) $menu->permission_delete === $permissions[3],
                'all_permissions_web' => DB::table('permissions')
                    ->where('guard_name', 'web')->whereIn('name', $permissions)->distinct()->count('name') === 4,
                'kol_bar_exact_and_active' => $category
                    && (string) $category->code === 'Kol-Bar'
                    && (string) $category->name === 'Kolom Bar'
                    && (bool) $category->is_active && $category->deleted_at === null,
                'legacy_api_route_preserved' => Route::has('cogs.uom-conversions.index'),
            ];

            return $this->reportI01(! in_array(false, $checks, true), [
                'checks' => $checks,
                'uom_menu_id' => $menu->id ?? null,
                'matrix_role_menu_rows' => $menu && Schema::hasTable('access_role_menu_permissions')
                    ? DB::table('access_role_menu_permissions')->where('menu_id', $menu->id)->count()
                    : null,
                'spatie_pivot_writes' => 0,
                'database_writes' => 0,
            ]);
        } catch (Throwable $error) {
            return $this->reportI01(false, ['error' => $error->getMessage()]);
        }
    }

    private function reportI01(bool $ok, array $details): int
    {
        $this->line(json_encode([
            'contract' => 'ERP-SKU-V1-I01',
            'mode' => 'READ_ONLY',
            'status' => $ok ? 'PASS' : 'FAIL',
            ...$details,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
