<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Diagnoses the 10 stale Warehouse Matrix actions without modifying DB. */
final class ErpBoS06Hf02MatrixAuditCommand extends Command
{
    protected $signature = 'erp-bo:s06-hf02-matrix-audit {--json : Output JSON}';
    protected $description = 'Read-only audit of unused Warehouse action permissions and I05 catalog blockers';

    private const UNUSED = [
        'warehouse.control.go_live.approve',
        'warehouse.control.reversal.run',
        'warehouse.report.audit.resolve', 'warehouse.report.audit.run',
        'warehouse.report.executive.resolve', 'warehouse.report.executive.run',
        'warehouse.report.finance.resolve', 'warehouse.report.finance.run',
        'warehouse.report.operations.resolve', 'warehouse.report.operations.run',
    ];

    public function handle(): int
    {
        $result = ['contract' => 'ERP-BO-SIMPLIFY-S06-HF02',
            'mode' => 'READ_ONLY_MATRIX_CATALOG_AUDIT',
            'database_writes' => 0, 'permission_grants' => 0,
            'removed_rows' => 0, 'runtime_http_verified' => false];
        foreach (['access_menus', 'access_role_menu_permissions', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                $result['status'] = 'MISSING_TABLE_SAFE_STOP';
                $result['missing_table'] = $table;
                return $this->emitResult($result);
            }
        }
        $columns = ['permission_view', 'permission_create', 'permission_update', 'permission_delete'];
        $details = [];
        $missingWeb = [];
        $used = 0;
        foreach (self::UNUSED as $permission) {
            $refs = [];
            foreach ($columns as $column) {
                $rows = DB::table('access_menus')->where($column, $permission)
                    ->get(['id', 'code', 'is_active']);
                foreach ($rows as $menu) {
                    $used++;
                    $refs[] = ['menu_code' => $menu->code,
                        'column' => $column, 'menu_active' => (bool) $menu->is_active,
                        'matrix_rows' => DB::table('access_role_menu_permissions')
                            ->where('menu_id', $menu->id)->count()];
                }
            }
            $exists = DB::table('permissions')->where('guard_name', 'web')
                ->where('name', $permission)->exists();
            if (! $exists && $refs !== []) $missingWeb[] = $permission;
            $details[] = ['permission' => $permission,
                'referenced_in_matrix' => count($refs) > 0,
                'web_catalog_present' => $exists, 'references' => $refs];
        }
        $result['status'] = $used === 0 ? 'STALE_MATRIX_REFERENCES_CLEAN' : 'STALE_MATRIX_ACTIONS_PRESENT';
        $result['stale_reference_count'] = $used;
        $result['missing_web_catalog_for_stale_refs'] = $missingWeb;
        $result['details'] = $details;
        $result['next'] = $used === 0
            ? 'Menu laporan tetap aktif; aksi tidak terpakai sudah bersih. Uji Access Matrix dan I05.'
            : 'Review lalu jalankan migrasi S06-HF02 khusus. Tidak menghapus menu aktif maupun transaksi.';
        return $this->emitResult($result);
    }

    private function emitResult(array $result): int
    {
        $this->line((string) json_encode($result,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return self::SUCCESS;
    }
}
