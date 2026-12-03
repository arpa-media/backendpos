<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/** Read-only inventory: catalog mapping never legitimizes inherited Spatie role grants. */
final class ErpFixV1I10Hf01RoleGrantAuditCommand extends Command
{
    protected $signature = 'erp-fix:i10-hf01-role-grant-audit';
    protected $description = 'Read-only ALL Spatie web role-permission edges, classified by Matrix catalog coverage';

    public function handle(): int
    {
        try {
            $permissions = $this->spatieName('permissions', 'permissions');
            $roles = $this->spatieName('roles', 'roles');
            $pivots = $this->spatieName('role_has_permissions', 'role_has_permissions');
            foreach (['access_menus', $permissions, $roles, $pivots] as $table) {
                if (! Schema::hasTable($table)) {
                    throw new RuntimeException("Required table {$table} missing.");
                }
            }

            $columns = ['permission_view', 'permission_create', 'permission_update', 'permission_delete'];
            foreach ($columns as $column) {
                if (! Schema::hasColumn('access_menus', $column)) {
                    throw new RuntimeException("Matrix column {$column} missing.");
                }
            }
            $owned = ['auth.me' => true, 'owner_overview.sale_detail.view' => true];
            foreach (DB::table('access_menus')->get($columns) as $menu) {
                foreach ($columns as $column) {
                    $name = trim((string) ($menu->{$column} ?? ''));
                    if ($name !== '') $owned[$name] = true;
                }
            }
            foreach (FundRequestV2V7I02MatrixCatalog::chamberEntitlements() as $item) {
                $owned[(string) $item['approval_view']] = true;
                $owned[(string) $item['approval_process']] = true;
            }

            $edges = DB::table($pivots.' as grants')
                ->join($permissions.' as permissions', 'permissions.id', '=', 'grants.permission_id')
                ->leftJoin($roles.' as roles', 'roles.id', '=', 'grants.role_id')
                ->where('permissions.guard_name', 'web')
                ->select('grants.role_id', 'roles.name as role_name', 'roles.guard_name as role_guard',
                    'permissions.name as permission_name')
                ->orderBy('roles.name')->orderBy('permissions.name')->get();

            $grouped = [];
            foreach ($edges as $edge) {
                $id = (string) $edge->role_id;
                if (! isset($grouped[$id])) {
                    $grouped[$id] = [
                        'role_id' => $id,
                        'role_name' => (string) ($edge->role_name ?? '(missing role)'),
                        'role_guard' => (string) ($edge->role_guard ?? '(missing)'),
                        'edge_count' => 0,
                        'mapped_catalog_role_grants' => [],
                        'unmapped_catalog_role_grants' => [],
                    ];
                }
                ++$grouped[$id]['edge_count'];
                $name = (string) $edge->permission_name;
                $bucket = isset($owned[$name]) ? 'mapped_catalog_role_grants' : 'unmapped_catalog_role_grants';
                $grouped[$id][$bucket][] = $name;
            }

            $unmappedCount = array_sum(array_map(static fn (array $role): int =>
                count($role['unmapped_catalog_role_grants']), array_values($grouped)));

            $this->line(json_encode([
                'contract' => 'ERP-FIX-V1-I10-HF01-ROLE-AUDIT',
                'mode' => 'READ_ONLY',
                'status' => $edges->count() ? 'ROLE_INHERITANCE_REQUIRES_EXPLICIT_CLASSIFICATION' : 'NO_SPATIE_WEB_ROLE_GRANTS',
                'spatie_web_role_grant_edges_total' => $edges->count(),
                'mapped_catalog_web_role_grant_edges' => $edges->count() - $unmappedCount,
                'non_matrix_web_role_grant_edges' => $unmappedCount,
                'distinct_role_count' => count($grouped),
                'roles' => array_values($grouped),
                'database_writes' => 0,
                'note' => 'ALL web role-permission edges require explicit authority review, even if the name is now catalog-mapped; catalog ownership does NOT mean this role-inherited grant came from Access Matrix. Count is edges, not users. Never auto-revoke Android POS legacy grants.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('I10-HF01 AUDIT SAFE STOP: '.$error->getMessage());
            return self::FAILURE;
        }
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
