<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\ErpFixV1I10LegacyMatrixCatalog as Catalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Explicit catalog registration only. No Access Role/Level rows or Spatie
 * role/permission pivots are created, modified, or deleted by this command.
 */
final class ErpFixV1I10Hf01RegisterCatalogCommand extends Command
{
    protected $signature = 'erp-fix:i10-hf01-matrix-catalog
        {--apply : Explicitly register only the 16 active legacy Matrix policy rows; V17 remains retired}
        {--rollback : Explicitly remove these rows, only if no role Matrix rows reference them}';

    protected $description = 'I10-HF02 guarded catalog: 16 active policy rows and retired V17 verification';

    public function handle(): int
    {
        try {
            if ($this->option('apply') && $this->option('rollback')) {
                throw new RuntimeException('--apply and --rollback cannot be combined.');
            }

            if (config('auth.defaults.guard') !== 'web'
                || ! is_array(config('auth.guards.web'))
                || (bool) config('permission.teams', false)) {
                throw new RuntimeException('Requires auth default guard web, configured web guard and Spatie teams=false.');
            }

            foreach (['access_menus', 'access_portals', 'access_role_menu_permissions'] as $table) {
                if (! Schema::hasTable($table)) {
                    throw new RuntimeException("Required Matrix table {$table} missing.");
                }
            }
            $permissionTable = $this->spatieName('permissions', 'permissions');
            if (! Schema::hasTable($permissionTable)) {
                throw new RuntimeException('Canonical Spatie permissions table missing.');
            }

            // ERP V7 I09 retired this legacy menu intentionally. Never
            // create a second V17 grant path, nor activate its historical row.
            $retiredV17State = $this->assertRetiredV17Catalog();

            $definitions = Catalog::permissions();
            $permissionNames = array_keys($definitions);
            $webNames = DB::table($permissionTable)->where('guard_name', 'web')
                ->whereIn('name', $permissionNames)->pluck('name')->map(fn ($value): string => (string) $value)->all();
            $missing = array_values(array_diff($permissionNames, $webNames));
            if ($missing !== []) {
                throw new RuntimeException('Missing canonical web permissions: '.implode(', ', $missing));
            }

            $portalCodes = array_values(array_unique(array_column($definitions, 'portal')));
            $portalIds = DB::table('access_portals')->where('is_active', true)
                ->whereIn('code', $portalCodes)->pluck('id', 'code')->all();
            foreach ($portalCodes as $code) {
                if (empty($portalIds[$code])) {
                    throw new RuntimeException("Active Matrix portal {$code} is missing.");
                }
            }

            $entries = [];
            foreach ($definitions as $permission => $definition) {
                $entries[$permission] = Catalog::row($permission, $definition, 900000 + count($entries));
            }

            // Validate all 16 exact active target rows and any collisions, including
            // inactive rows. A wrong pre-existing mapping must stop execution.
            $codes = array_column($entries, 'code');
            $paths = array_column($entries, 'path');
            $found = DB::table('access_menus')
                ->where(fn ($query) => $query->whereIn('code', $codes)
                    ->orWhereIn('path', $paths)
                    ->orWhereIn('permission_update', $permissionNames))
                ->get();
            $present = [];
            foreach ($found as $menu) {
                $permission = (string) ($menu->permission_update ?? '');
                if (! isset($entries[$permission])) {
                    throw new RuntimeException('A reserved code/path conflicts with an unrelated Matrix catalog row.');
                }
                $expected = $entries[$permission];
                foreach (['code', 'name', 'path', 'sort_order', 'permission_view', 'permission_create',
                    'permission_update', 'permission_delete', 'is_active'] as $key) {
                    $actual = $menu->{$key};
                    if ($key === 'sort_order') $actual = (int) $actual;
                    if ($key === 'is_active') $actual = (bool) $actual;
                    if ($actual !== $expected[$key]) {
                        throw new RuntimeException("Catalog row {$expected['code']} has conflicting {$key}.");
                    }
                }
                if ((string) $menu->portal_id !== (string) $portalIds[$expected['portal_code']]) {
                    throw new RuntimeException("Catalog row {$expected['code']} has unexpected portal.");
                }
                $present[$permission] = (string) $menu->id;
            }
            $total = count($entries);
            if ($present !== [] && count($present) !== $total) {
                throw new RuntimeException('Partial catalog detected; manual read-only review required.');
            }

            $apply = (bool) $this->option('apply');
            $rollback = (bool) $this->option('rollback');
            if ($rollback && count($present) !== $total) {
                throw new RuntimeException('Rollback requires the exact complete I10-HF01 catalog.');
            }
            if ($rollback && DB::table('access_role_menu_permissions')->whereIn('menu_id', array_values($present))->exists()) {
                throw new RuntimeException('Rollback blocked: one or more roles already reference a policy-only Matrix row.');
            }

            $writes = 0;
            if ($apply && $present === []) {
                DB::transaction(function () use ($entries, $portalIds): void {
                    $now = now();
                    foreach ($entries as $entry) {
                        $portalCode = $entry['portal_code'];
                        unset($entry['portal_code']);
                        DB::table('access_menus')->insert([
                            ...$entry,
                            'id' => (string) Str::ulid(),
                            'portal_id' => (string) $portalIds[$portalCode],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }, 3);
                $writes = count($entries);
            } elseif ($rollback) {
                DB::transaction(function () use ($present, $entries, $portalIds, &$writes): void {
                    // Lock all parent rows. InnoDB FK checks then serialize any
                    // concurrent role-menu insert against this rollback.
                    $locked = DB::table('access_menus')->whereIn('id', array_values($present))
                        ->lockForUpdate()->get();
                    if ($locked->count() !== count($entries)) {
                        throw new RuntimeException('Catalog changed concurrently; rollback cancelled.');
                    }
                    foreach ($locked as $menu) {
                        $permission = (string) $menu->permission_update;
                        $expected = $entries[$permission] ?? null;
                        if ($expected === null || $present[$permission] !== (string) $menu->id
                            || (string) $menu->code !== $expected['code']
                            || (string) $menu->path !== $expected['path']
                            || (string) $menu->portal_id !== (string) $portalIds[$expected['portal_code']]) {
                            throw new RuntimeException('Catalog mutated concurrently; rollback cancelled.');
                        }
                    }
                    if (DB::table('access_role_menu_permissions')->whereIn('menu_id', array_values($present))->exists()) {
                        throw new RuntimeException('Rollback blocked: Matrix role rows were created concurrently.');
                    }
                    $writes = (int) DB::table('access_menus')->whereIn('id', array_values($present))->delete();
                    if ($writes !== count(Catalog::permissions())) {
                        throw new RuntimeException('Incomplete rollback; transaction cancelled.');
                    }
                }, 3);
            }

            $status = $rollback ? 'ROLLED_BACK' : ($apply
                ? ($present === [] ? 'CATALOG_REGISTERED' : 'ALREADY_REGISTERED')
                : ($present === [] ? 'READY_FOR_EXPLICIT_CATALOG_APPLY' : 'CATALOG_PRESENT'));
            $this->line(json_encode([
                'contract' => 'ERP-FIX-V1-I10-HF01',
                'revision' => 'I10-HF02-RETIRED-V17',
                'mode' => $rollback ? 'ROLLBACK' : ($apply ? 'APPLY' : 'READ_ONLY'),
                'status' => $status,
                'policy_menu_count' => $total,
                'retired_v17_catalog_state' => $retiredV17State,
                'retired_v17_grants_written' => 0,
                'preexisting_exact_count' => count($present),
                'matrix_catalog_rows_written' => $writes,
                'access_role_or_level_rows_written' => 0,
                'spatie_pivot_writes' => 0,
                'next_step' => 'Grant Edit deliberately in Access Matrix, maintain parent portal View, then explicitly reconcile users via User Management.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('I10-HF02 SAFE STOP: '.$error->getMessage());
            return self::FAILURE;
        }
    }

    private function assertRetiredV17Catalog(): string
    {
        $permission = Catalog::RETIRED_V17_PERMISSION;
        $code = Catalog::RETIRED_V17_MENU_CODE;
        $query = DB::table('access_menus')->where('code', $code);
        foreach (['permission_view', 'permission_create', 'permission_update', 'permission_delete'] as $column) {
            $query->orWhere($column, $permission);
        }
        $rows = $query->get();
        if ($rows->isEmpty()) return 'HISTORICAL_ROW_ABSENT_NO_REACTIVATION';

        foreach ($rows as $row) {
            if ((string) $row->code !== $code
                || (string) ($row->permission_update ?? '') !== $permission
                || (bool) $row->is_active) {
                throw new RuntimeException('V17 retirement conflict: legacy permission belongs to a different or active Matrix row. Inspect read-only; never auto-revive.');
            }
        }
        if ($rows->count() !== 1) {
            throw new RuntimeException('More than one historical V17 Matrix row found. Manual review required.');
        }

        return 'RETIRED_INACTIVE_PRESERVED';
    }

    private function spatieName(string $key, string $fallback): string
    {
        $name = (string) config('permission.table_names.'.$key, $fallback);
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new RuntimeException('Invalid configured Spatie table identifier.');
        }
        return $name;
    }
}
