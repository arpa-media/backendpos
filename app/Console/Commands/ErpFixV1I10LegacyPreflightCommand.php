<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\ErpFixV1I10LegacyMatrixCatalog as Catalog;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** READ_ONLY. Inventory of legacy stage/override contracts before I10 rollout. */
final class ErpFixV1I10LegacyPreflightCommand extends Command
{
    protected $signature = 'erp-fix:i10-legacy-preflight {--strict : Fail if catalog, V17 retirement, or inherited Spatie role audit is unresolved}';
    protected $description = 'Read-only I10 readiness: legacy approval and Warehouse override Matrix coverage';

    private const STAGES = [
        'purchasing.fund_request.approve_chamber',
        'v17.chamber_approval.approve',
        'purchasing.fund_request.approve_executive',
        'purchasing.fund_request.approve_stock',
        'purchasing.fund_request.approve_ceo',
        'purchasing.fund_request.review_ga',
        'purchasing.purchase_order.approve_finance_1',
        'purchasing.purchase_order.approve_finance_2',
        'purchasing.service_order.approve_finance_1',
        'purchasing.service_order.approve_finance_2',
        'purchasing.reimburse_order.approve_finance_1',
        'purchasing.reimburse_order.approve_finance_2',
        'warehouse.fulfillment.task.override',
        'warehouse.transfer.checker.override',
        'warehouse.procurement.purchase.override',
        'warehouse.stock_in.keeper.override',
        'warehouse.production.checker.override',
        'warehouse.receiving.outlet.view',
        'stock_inventory.request_stock.view',
    ];

    public function handle(): int
    {
        $permissionTable = (string) config('permission.table_names.permissions', 'permissions');
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $permissionTable)
            || ! Schema::hasTable('access_menus') || ! Schema::hasTable($permissionTable)) {
            $this->error('I10 READ_ONLY BLOCKED: required Access Matrix/Spatie table missing.');
            return self::FAILURE;
        }

        $availableColumns = array_values(array_filter(
            ['permission_view', 'permission_create', 'permission_update', 'permission_delete'],
            static fn (string $column): bool => Schema::hasColumn('access_menus', $column),
        ));
        if ($availableColumns === []) {
            $this->error('I10 READ_ONLY BLOCKED: Access Matrix menu permission columns unavailable.');
            return self::FAILURE;
        }

        $mapped = [];
        $allMapped = ['auth.me' => true, 'owner_overview.sale_detail.view' => true];
        foreach (DB::table('access_menus')->where('is_active', true)->get($availableColumns) as $menu) {
            foreach ($availableColumns as $column) {
                $name = trim((string) ($menu->{$column} ?? ''));
                if ($name !== '') $mapped[$name] = true;
            }
        }
        foreach (DB::table('access_menus')->get($availableColumns) as $menu) {
            foreach ($availableColumns as $column) {
                $name = trim((string) ($menu->{$column} ?? ''));
                if ($name !== '') $allMapped[$name] = true;
            }
        }
        foreach (FundRequestV2V7I02MatrixCatalog::chamberEntitlements() as $item) {
            $allMapped[(string) $item['approval_view']] = true;
            $allMapped[(string) $item['approval_process']] = true;
        }
        // ERP V7 I09 intentionally retired the V17 hierarchy. Requiring an
        // ACTIVE V17 Matrix menu would resurrect an obsolete approval route.
        $requiredStages = array_values(array_diff(self::STAGES, Catalog::retiredPermissions()));
        $retiredRows = DB::table('access_menus')
            ->where('code', Catalog::RETIRED_V17_MENU_CODE)
            ->orWhere('permission_update', Catalog::RETIRED_V17_PERMISSION)
            ->get(['code', 'permission_update', 'is_active']);
        $retiredConflict = isset($mapped[Catalog::RETIRED_V17_PERMISSION])
            || $retiredRows->contains(static fn ($row): bool =>
                (string) $row->code !== Catalog::RETIRED_V17_MENU_CODE
                || (string) ($row->permission_update ?? '') !== Catalog::RETIRED_V17_PERMISSION
                || (bool) $row->is_active);

        $web = DB::table($permissionTable)->where('guard_name', 'web')
            ->whereIn('name', $requiredStages)->pluck('name')
            ->map(static fn ($value): string => (string) $value)->all();

        $unmapped = array_values(array_diff($requiredStages, array_keys($mapped)));
        $missingWeb = array_values(array_diff($requiredStages, $web));
        sort($unmapped, SORT_STRING);
        sort($missingWeb, SORT_STRING);
        $unownedWebIds = DB::table($permissionTable)->where('guard_name', 'web')
            ->whereNotIn('name', array_keys($allMapped))->pluck('id')->all();
        $pivotTables = [
            'direct' => (string) config('permission.table_names.model_has_permissions', 'model_has_permissions'),
            'role' => (string) config('permission.table_names.role_has_permissions', 'role_has_permissions'),
        ];
        $unexpectedGrantCounts = [];
        foreach ($pivotTables as $kind => $table) {
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) || ! Schema::hasTable($table)) {
                $this->error('I10 READ_ONLY BLOCKED: missing/invalid Spatie pivot table.');
                return self::FAILURE;
            }
            $unexpectedGrantCounts[$kind] = $unownedWebIds === [] ? 0 : (int) DB::table($table)
                ->whereIn('permission_id', $unownedWebIds)->count();
        }
        // Catalog ownership alone is insufficient: every role-inherited web
        // grant can be effective independently of a role/level Matrix row.
        // Review ALL role edges, including those newly catalog-mapped by HF01.
        $allWebIds = DB::table($permissionTable)->where('guard_name', 'web')->pluck('id')->all();
        $totalWebRoleEdges = $allWebIds === [] ? 0 : (int) DB::table($pivotTables['role'])
            ->whereIn('permission_id', $allWebIds)->count();
        $ready = ! $retiredConflict && $unmapped === [] && $missingWeb === []
            && $unexpectedGrantCounts['direct'] === 0 && $unexpectedGrantCounts['role'] === 0
            && $totalWebRoleEdges === 0;
        $catalogReady = ! $retiredConflict && $unmapped === [] && $missingWeb === [];

        $this->line(json_encode([
            'contract' => 'ERP-FIX-V1-I10',
            'revision' => 'I10-HF02-RETIRED-V17',
            'mode' => 'READ_ONLY',
            'status' => $retiredConflict ? 'RETIRED_V17_STATE_CONFLICT' : ($ready ? 'LEGACY_STAGE_CATALOG_READY' : ($catalogReady
                ? 'MATRIX_CATALOG_READY_ROLE_GRANTS_NEED_REVIEW'
                : 'REQUIRES_EXPLICIT_MATRIX_CATALOG_REVIEW')),
            'legacy_stage_count' => count(self::STAGES),
            'required_active_stage_count' => count($requiredStages),
            'retired_stage_count' => count(Catalog::retiredPermissions()),
            'retired_v17_matrix_conflict' => $retiredConflict,
            'retired_v17_catalog_rows_found' => $retiredRows->count(),
            'unmapped_matrix_catalog' => $unmapped,
            'missing_web_catalog' => $missingWeb,
            'non_matrix_web_direct_grant_count' => $unexpectedGrantCounts['direct'],
            'non_matrix_web_role_grant_count' => $unexpectedGrantCounts['role'],
            'spatie_web_role_grant_edges_total' => $totalWebRoleEdges,
            'database_writes' => 0,
            'next_step' => $retiredConflict
                ? 'Historical V17 menu must remain inactive; inspect its Matrix rows read-only. Never auto-reactivate it.'
                : ($catalogReady
                ? 'Run erp-fix:i10-hf01-role-grant-audit to classify ALL inherited web role edges (even catalog-mapped); do not auto-revoke. Access Matrix Edit and explicit reconciliation own stage grants.'
                : 'Do not manually insert Spatie pivots. Register 16 active catalog rows explicitly with erp-fix:i10-hf01-matrix-catalog --apply, then review Access Matrix.'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $ready || ! $this->option('strict') ? self::SUCCESS : self::FAILURE;
    }
}
