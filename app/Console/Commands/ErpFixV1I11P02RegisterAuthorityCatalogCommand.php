<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\ErpFixV1I10LegacyMatrixCatalog as I10Catalog;
use App\Support\ErpFixV1I11P02AuthorityCatalog as Catalog;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Classification/registration of 68 previously-unmapped web permission names.
 * Read-only by default. --apply/--rollback affect access_menus ONLY.
 * No Matrix role, user, token, role_has_permissions or model_has_permissions writes.
 */
final class ErpFixV1I11P02RegisterAuthorityCatalogCommand extends Command
{
    protected $signature = 'erp-fix:i11-p02-authority-catalog
        {--apply : Explicitly register the 68 reviewed policy-only catalog rows}
        {--rollback : Explicitly remove those rows, ONLY if no Matrix role references exist}';

    protected $description = 'I11-P02 explicit Matrix catalog classification without any grants';

    public function handle(): int
    {
        try {
            $apply = (bool) $this->option('apply');
            $rollback = (bool) $this->option('rollback');
            if ($apply && $rollback) throw new RuntimeException('--apply and --rollback are mutually exclusive.');
            // The Sanctum authentication default is independent of Spatie's
            // canonical business permission namespace. Never change AUTH_GUARD.
            if (! is_array(config('auth.guards.web')) || (bool) config('permission.teams', false)) {
                throw new RuntimeException('Requires configured Spatie web guard and teams disabled; no writes performed.');
            }

            $permissionTable = $this->spatieTable('permissions', 'permissions');
            $rolePivot = $this->spatieTable('role_has_permissions', 'role_has_permissions');
            $roleTable = $this->spatieTable('roles', 'roles');
            foreach (['access_menus', 'access_portals', 'access_role_menu_permissions',
                $permissionTable, $rolePivot, $roleTable] as $table) {
                if (! Schema::hasTable($table)) throw new RuntimeException("Required table {$table} missing.");
            }
            $columns = ['permission_view', 'permission_create', 'permission_update', 'permission_delete'];
            foreach ([...$columns, 'is_active', 'path', 'code', 'portal_id', 'sort_order'] as $column) {
                if (! Schema::hasColumn('access_menus', $column)) {
                    throw new RuntimeException("Required access_menus column {$column} missing.");
                }
            }

            // I10 remains authoritative for retired V17 and hidden policy-only UI.
            $i10PermissionNames = array_keys(I10Catalog::permissions());
            $activeI10 = DB::table('access_menus')->where('is_active', true)
                ->whereIn('permission_update', $i10PermissionNames)
                ->distinct()->pluck('permission_update')->all();
            if (count(array_diff($i10PermissionNames, $activeI10)) > 0) {
                throw new RuntimeException('I10 policy catalog incomplete. Finish I10-HF02 first; no writes.');
            }
            $v17Rows = DB::table('access_menus')->where('code', I10Catalog::RETIRED_V17_MENU_CODE)
                ->orWhere('permission_update', I10Catalog::RETIRED_V17_PERMISSION)
                ->get(['code', 'permission_update', 'is_active']);
            if ($v17Rows->contains(static fn ($row): bool =>
                (string) $row->code !== I10Catalog::RETIRED_V17_MENU_CODE
                || (string) ($row->permission_update ?? '') !== I10Catalog::RETIRED_V17_PERMISSION
                || (bool) $row->is_active)) {
                throw new RuntimeException('Retired V17 approval catalog conflict; no resurrection permitted.');
            }

            $definitions = Catalog::definitions();
            $permissionNames = array_keys($definitions);
            $webNames = DB::table($permissionTable)->where('guard_name', 'web')
                ->whereIn('name', $permissionNames)->pluck('name')->all();
            $missing = array_values(array_diff($permissionNames, $webNames));
            if ($missing !== []) throw new RuntimeException('Missing canonical web permissions: '.implode(', ', $missing));

            $portalCodes = array_values(array_unique(array_column($definitions, 'portal')));
            $portalIds = DB::table('access_portals')->where('is_active', true)
                ->whereIn('code', $portalCodes)->pluck('id', 'code')->all();
            foreach ($portalCodes as $portal) {
                if (empty($portalIds[$portal])) {
                    throw new RuntimeException("Active Matrix portal {$portal} not found; no writes.");
                }
            }

            $entries = [];
            foreach ($definitions as $permission => $metadata) {
                $entries[$permission] = Catalog::row($permission, $metadata, 910000 + count($entries));
                if (! I10Catalog::isPolicyPath($entries[$permission]['path'])) {
                    throw new RuntimeException('Policy row is not hidden by I10 Matrix implementation.');
                }
            }

            // Reject all alias/permission collisions, including inactive rows or
            // a permission used in View/Create/Delete by some other Matrix menu.
            $codes = array_column($entries, 'code');
            $paths = array_column($entries, 'path');
            $found = DB::table('access_menus')->where(function ($query) use ($codes, $paths, $columns, $permissionNames) {
                $query->whereIn('code', $codes)->orWhereIn('path', $paths);
                foreach ($columns as $column) $query->orWhereIn($column, $permissionNames);
            })->get();
            $present = [];
            foreach ($found as $menu) {
                $permission = (string) ($menu->permission_update ?? '');
                if (! isset($entries[$permission]) || isset($present[$permission])) {
                    throw new RuntimeException('Unrelated or duplicate Access Matrix catalog mapping collision.');
                }
                $expected = $entries[$permission];
                foreach (['code', 'name', 'path', 'sort_order', ...$columns, 'is_active'] as $key) {
                    $actual = $menu->{$key};
                    if ($key === 'sort_order') $actual = (int) $actual;
                    if ($key === 'is_active') $actual = (bool) $actual;
                    if ($actual !== $expected[$key]) {
                        throw new RuntimeException("Catalog row {$expected['code']} has conflicting {$key}; SAFE STOP.");
                    }
                }
                if ((string) $menu->portal_id !== (string) $portalIds[$expected['portal_code']]) {
                    throw new RuntimeException("Catalog row {$expected['code']} has unexpected portal.");
                }
                $present[$permission] = (string) $menu->id;
            }
            if ($present !== [] && count($present) !== count($entries)) {
                throw new RuntimeException('Partial I11-P02 catalog found; review exact rows, do not overwrite.');
            }

            // Inventory ALL role edge names, not only previously unowned grants:
            // mapping a permission to a Matrix row DOES NOT authorize its
            // existing role_has_permissions inheritance.
            $classifiedRoleEdges = DB::table($rolePivot.' as grants')
                ->join($permissionTable.' as permissions', 'permissions.id', '=', 'grants.permission_id')
                ->where('permissions.guard_name', 'web')
                ->whereIn('permissions.name', $permissionNames)->count();
            $adminAccessRoleEdges = DB::table($rolePivot.' as grants')
                ->join($permissionTable.' as permissions', 'permissions.id', '=', 'grants.permission_id')
                ->where('permissions.guard_name', 'web')->where('permissions.name', 'admin.access')->count();
            $allOwned = ['auth.me' => true, 'owner_overview.sale_detail.view' => true];
            foreach (DB::table('access_menus')->get($columns) as $menu) {
                foreach ($columns as $column) {
                    $name = trim((string) ($menu->{$column} ?? ''));
                    if ($name !== '') $allOwned[$name] = true;
                }
            }
            foreach (FundRequestV2V7I02MatrixCatalog::chamberEntitlements() as $row) {
                $allOwned[(string) $row['approval_view']] = true;
                $allOwned[(string) $row['approval_process']] = true;
            }
            foreach ($permissionNames as $permission) $allOwned[$permission] = true;
            $unknownRoleEdges = DB::table($rolePivot.' as grants')
                ->join($permissionTable.' as permissions', 'permissions.id', '=', 'grants.permission_id')
                ->where('permissions.guard_name', 'web')
                ->whereNotIn('permissions.name', array_keys($allOwned))->count();
            if ($apply && $unknownRoleEdges > 0) {
                throw new RuntimeException("{$unknownRoleEdges} newly unclassified web role edges exist; audit & rebase before applying.");
            }

            $matrixReferenceCount = $present === [] ? 0 : DB::table('access_role_menu_permissions')
                ->whereIn('menu_id', array_values($present))->count();
            if ($rollback && count($present) !== count($entries)) {
                throw new RuntimeException('Rollback requires exactly 68 I11-P02 catalog rows.');
            }
            if ($rollback && $matrixReferenceCount > 0) {
                throw new RuntimeException('Rollback blocked: Matrix role/level rows reference I11-P02 policies.');
            }

            $writes = 0;
            if ($apply && $present === []) {
                DB::transaction(function () use ($entries, $portalIds): void {
                    $now = now();
                    foreach ($entries as $entry) {
                        $portal = $entry['portal_code'];
                        unset($entry['portal_code']);
                        DB::table('access_menus')->insert([
                            ...$entry,
                            'id' => (string) Str::ulid(),
                            'portal_id' => (string) $portalIds[$portal],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }, 3);
                $writes = count($entries);
            } elseif ($rollback) {
                DB::transaction(function () use ($present, $entries, $portalIds, &$writes): void {
                    $locked = DB::table('access_menus')->whereIn('id', array_values($present))
                        ->lockForUpdate()->get();
                    if ($locked->count() !== count($entries)) {
                        throw new RuntimeException('Concurrent catalog change; rollback denied.');
                    }
                    foreach ($locked as $menu) {
                        $permission = (string) ($menu->permission_update ?? '');
                        $expected = $entries[$permission] ?? null;
                        if (! $expected || $present[$permission] !== (string) $menu->id
                            || (string) $menu->code !== $expected['code']
                            || (string) $menu->path !== $expected['path']
                            || (string) $menu->name !== $expected['name']
                            || (int) $menu->sort_order !== $expected['sort_order']
                            || (bool) $menu->is_active !== $expected['is_active']
                            || (string) $menu->portal_id !== (string) $portalIds[$expected['portal_code']]
                            || $menu->permission_view !== null || $menu->permission_create !== null
                            || $menu->permission_delete !== null) {
                            throw new RuntimeException('Catalog changed while rolling back; SAFE STOP.');
                        }
                    }
                    if (DB::table('access_role_menu_permissions')->whereIn('menu_id', array_values($present))->exists()) {
                        throw new RuntimeException('Concurrent role/level Matrix reference; rollback denied.');
                    }
                    $writes = (int) DB::table('access_menus')->whereIn('id', array_values($present))->delete();
                    if ($writes !== count($entries)) {
                        throw new RuntimeException('Incomplete rollback; transaction cancelled.');
                    }
                }, 3);
            }

            $byDomain = [];
            foreach ($definitions as $metadata) {
                $key = $metadata['portal'].'/'.$metadata['domain'];
                $byDomain[$key] = ($byDomain[$key] ?? 0) + 1;
            }
            ksort($byDomain, SORT_STRING);
            $status = $rollback ? 'CATALOG_ROLLED_BACK' : ($apply
                ? ($present === [] ? 'CATALOG_REGISTERED_NO_GRANTS' : 'ALREADY_REGISTERED_NO_WRITES')
                : ($present === [] ? 'READY_FOR_EXPLICIT_APPLY' : 'CATALOG_PRESENT_ROLE_AUTHORITY_PENDING'));
            $this->line(json_encode([
                'contract' => 'ERP-FIX-V1-I11-P02',
                'mode' => $rollback ? 'ROLLBACK' : ($apply ? 'APPLY' : 'READ_ONLY'),
                'status' => $status,
                'unique_permissions_classified' => count($definitions),
                'active_policy_catalog_rows' => count(array_filter($definitions,
                    static fn ($meta): bool => $meta['state'] === 'ACTIVE_POLICY')),
                'inactive_review_only' => ['admin.access'],
                'classification_by_domain' => $byDomain,
                'preexisting_exact_catalog_rows' => count($present),
                'role_edges_matching_classification' => $classifiedRoleEdges,
                'role_grant_edges_admin_access_still_present' => $adminAccessRoleEdges,
                'other_unclassified_web_role_edges' => $unknownRoleEdges,
                'matrix_role_level_references_to_p02' => $matrixReferenceCount,
                'matrix_catalog_rows_written' => $writes,
                'access_role_or_level_rows_written' => 0,
                'spatie_pivot_writes' => 0,
                'approval_history_writes' => 0,
                'runtime_matrix_enforcement' => 'NOT_CHANGED_P03_PENDING',
                'database_writes' => $writes,
                'next_step' => 'Review Edit rights in Access Matrix only for vetted active policies; parent portal View required; explicitly reconcile users in User Management. Never manually edit Spatie pivots. I11-P03 runtime denial tests remain BLOCKED.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('I11-P02 SAFE STOP: '.$error->getMessage());
            return self::FAILURE;
        }
    }

    private function spatieTable(string $key, string $default): string
    {
        $name = (string) config('permission.table_names.'.$key, $default);
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new RuntimeException('Unsafe configured Spatie table identifier.');
        }
        return $name;
    }
}
