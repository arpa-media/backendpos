<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Production-safe read-only catalog/schema/audit check; never exposes full bank details. */
final class ErpPdFlowV2I03VendorAuditCommand extends Command
{
    protected $signature = 'erp-pd-flow:v2-i03-vendor-audit {--json} {--limit=200}';
    protected $description = 'READ ONLY: inspect I03 global vendor registration and event-version parity.';

    public function handle(): int
    {
        $limit = max(1, min(500, (int)$this->option('limit')));
        $tables = ['pd_v2_vendors', 'pd_v2_vendor_events', 'access_menus', 'access_portals', 'permissions'];
        $missing = array_values(array_filter($tables, static fn (string $t): bool => !Schema::hasTable($t)));
        $permissionNames = [
            'purchasing.vendor.view', 'purchasing.vendor.create',
            'purchasing.vendor.update', 'purchasing.vendor.delete',
        ];
        $grants = [];
        $menu = null;
        if (Schema::hasTable('access_menus')) {
            $menu = DB::table('access_menus')->where('code', 'purchasing-vendor-master')->first();
        }
        if (Schema::hasTable('permissions')) {
            foreach ($permissionNames as $permission) {
                $grants[$permission] = DB::table('permissions')->where('name', $permission)
                    ->where('guard_name', 'web')->exists();
            }
        }
        $sampled = 0;
        $versionGaps = 0;
        $missingAudit = 0;
        $vendorCount = 0;
        $archived = 0;
        $eventCount = 0;
        if (!in_array('pd_v2_vendors', $missing, true) && !in_array('pd_v2_vendor_events', $missing, true)) {
            $vendorCount = DB::table('pd_v2_vendors')->count();
            $archived = DB::table('pd_v2_vendors')->where('is_active', false)->count();
            $eventCount = DB::table('pd_v2_vendor_events')->count();
            foreach (DB::table('pd_v2_vendors')->select('id', 'version')->orderBy('id')->limit($limit)->get() as $row) {
                $sampled++;
                $latest = DB::table('pd_v2_vendor_events')->where('vendor_id', $row->id)
                    ->max('to_version');
                if ($latest === null) $missingAudit++;
                elseif ((int)$latest !== (int)$row->version) $versionGaps++;
            }
        }
        $menuValid = $menu && (string)$menu->path === '/purchasing/vendors'
            && (string)$menu->permission_view === 'purchasing.vendor.view'
            && (string)$menu->permission_create === 'purchasing.vendor.create'
            && (string)$menu->permission_update === 'purchasing.vendor.update'
            && (string)$menu->permission_delete === 'purchasing.vendor.delete'
            && (bool)$menu->is_active;
        $ready = $missing === [] && $menuValid && !in_array(false, $grants, true)
            && $missingAudit === 0 && $versionGaps === 0;
        $result = [
            'contract' => 'ERP-PD-FLOW-V2-I03', 'mode' => 'READ_ONLY',
            'status' => $ready ? 'CATALOG_READY_HTTP_PENDING' : 'REVIEW_REQUIRED',
            'scope' => 'GLOBAL_ALL_PT_NO_TRANSACTION_DATA',
            'missing_tables' => $missing, 'matrix_menu_valid' => (bool)$menuValid,
            'spatie_web_permissions' => $grants,
            'vendor_count' => $vendorCount, 'archived_count' => $archived,
            'audit_event_count' => $eventCount, 'sampled' => $sampled,
            'missing_audit' => $missingAudit, 'version_mismatches' => $versionGaps,
            'runtime_http_verified' => false, 'database_writes' => 0,
            'note' => 'No account numbers decrypted; manual role/matrix grants and HTTP 401/403 still required.',
        ];
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $ready ? self::SUCCESS : self::FAILURE;
    }
}
