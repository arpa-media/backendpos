<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * ERP-FIX-PR-I00: bounded, read-only capability and data-contract preflight.
 * No repair, syncPermissions, schema modification, account disclosure or writes.
 */
final class ErpFixPrI00BaselineReadinessCommand extends Command
{
    protected $signature = 'erp-fix-pr:i00-readiness
        {--company=ALL : ALL, BKJB or MDMF}
        {--strict : Exit non-zero if any warning or blocker is present}
        {--json : Print structured JSON (the default output is also JSON)}';

    protected $description = 'Read-only ERP Purchase Request I00 baseline, permission, scope, COA and PR/PO diagnostic.';

    private const CONTRACT = 'ERP-FIX-PR-I00';
    private const COMPANIES = ['BKJB', 'MDMF'];
    private const REQUIRED_TABLES = [
        'pur_v2_requests', 'pur_v2_purchase_orders', 'pur_v2_request_events',
        'pur_v2_finance_reviews', 'pur_v2_disbursements', 'pur_v2_goods_receipts',
        'outlets', 'finance_outlet_company_mappings', 'finance_companies',
        'finance_treasury_accounts', 'finance_chart_of_accounts',
        'finance_v11_company_coas', 'access_menus', 'access_role_menu_permissions',
        'permissions', 'migrations',
    ];

    public function handle(): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        if ($company !== 'ALL' && !in_array($company, self::COMPANIES, true)) {
            $this->line(json_encode([
                'contract' => self::CONTRACT,
                'status' => 'SAFE_STOP_INVALID_COMPANY',
                'mode' => 'READ_ONLY',
                'allowed' => ['ALL', ...self::COMPANIES],
                'database_writes' => 0,
            ], JSON_UNESCAPED_SLASHES));
            return self::FAILURE;
        }

        $warnings = [];
        $blockers = [];
        $report = [
            'contract' => self::CONTRACT,
            'mode' => 'READ_ONLY',
            'company_filter' => $company,
            'database_writes' => 0,
            'http_runtime_verified' => false,
            'document_numbers_changed' => 0,
            'permissions_changed' => 0,
            'runtime' => [
                'laravel_version' => app()->version(),
                'php_version' => PHP_VERSION,
                'app_timezone' => (string) config('app.timezone'),
                'sanctum_guard_exists' => array_key_exists('sanctum', (array) config('auth.guards', [])),
                'default_auth_guard' => (string) config('auth.defaults.guard'),
                'spatie_teams_enabled' => (bool) config('permission.teams', false),
                'spatie_web_guard_exists' => array_key_exists('web', (array) config('auth.guards', [])),
            ],
        ];

        $files = [
            'pr_draft' => 'app/Services/PurchasingV2/FundRequestV2DraftService.php',
            'po_issue' => 'app/Services/PurchasingV2/FundRequestV2FinanceApproverService.php',
            'finance_review' => 'app/Services/PurchasingV2/FundRequestV2FinanceReviewerService.php',
            'scope' => 'app/Services/PurchasingV2/FundRequestV2LauncherContextService.php',
            'release' => 'app/Services/PurchasingV2/FundRequestV2ReleaseService.php',
        ];
        $report['source_contracts'] = [];
        foreach ($files as $name => $relative) {
            $exists = is_file(base_path($relative));
            $report['source_contracts'][$name] = $exists ? 'PRESENT' : 'MISSING';
            if (!$exists) $blockers[] = 'SOURCE_MISSING_'.$name;
        }

        $routeCounts = ['purchasing_v2' => 0, 'purchasing' => 0];
        foreach (Route::getRoutes() as $route) {
            $uri = (string) $route->uri();
            if (str_contains($uri, 'purchasing-v2')) ++$routeCounts['purchasing_v2'];
            elseif (str_contains($uri, 'purchasing')) ++$routeCounts['purchasing'];
        }
        $report['route_counts'] = $routeCounts;
        if ($routeCounts['purchasing_v2'] < 1) $blockers[] = 'NO_PURCHASING_V2_ROUTES';

        if (!(bool) $report['runtime']['sanctum_guard_exists']) $warnings[] = 'SANCTUM_GUARD_NOT_IN_AUTH_CONFIG';
        if (!(bool) $report['runtime']['spatie_web_guard_exists']) $blockers[] = 'WEB_GUARD_MISSING';
        if ((bool) $report['runtime']['spatie_teams_enabled']) $warnings[] = 'SPATIE_TEAMS_ENABLED_REVIEW';

        try {
            DB::selectOne('SELECT 1 AS online');
        } catch (Throwable $error) {
            $report['database'] = [
                'connected' => false,
                'failure_class' => class_basename($error),
                'note' => 'Connection failure details intentionally omitted to protect credentials.',
            ];
            $blockers[] = 'DATABASE_UNAVAILABLE';
            return $this->finish($report, $warnings, $blockers);
        }

        $present = [];
        foreach (self::REQUIRED_TABLES as $table) {
            try {
                $present[$table] = Schema::hasTable($table);
            } catch (Throwable $error) {
                $present[$table] = false;
                $warnings[] = 'SCHEMA_PROBE_ERROR_'.$table;
            }
        }
        $missing = array_keys(array_filter($present, static fn (bool $exists): bool => !$exists));
        $report['database'] = [
            'connected' => true,
            'table_present' => $present,
            'missing_required_tables' => $missing,
        ];
        if ($missing !== []) $blockers[] = 'SCHEMA_REQUIRED_TABLES_MISSING';

        $requiredColumns = [
            'pur_v2_requests' => ['id', 'request_number', 'mode', 'category_code', 'source_chamber',
                'company_code', 'outlet_id', 'status', 'context_snapshot'],
            'pur_v2_purchase_orders' => ['id', 'request_id', 'order_number', 'company_code', 'status'],
            'outlets' => ['id', 'type', 'is_active'],
            'finance_v11_company_coas' => ['id', 'company_code', 'account_type', 'is_postable', 'is_active'],
            'finance_treasury_accounts' => ['id', 'company_code', 'account_type', 'finance_coa_id'],
        ];
        $report['database']['missing_columns'] = [];
        foreach ($requiredColumns as $table => $columns) {
            if (empty($present[$table])) continue;
            try {
                $actual = Schema::getColumnListing($table);
                $notFound = array_values(array_diff($columns, $actual));
                if ($notFound !== []) $report['database']['missing_columns'][$table] = $notFound;
            } catch (Throwable $error) {
                $report['database']['missing_columns'][$table] = ['PROBE_FAILED'];
            }
        }
        if ($report['database']['missing_columns'] !== []) $blockers[] = 'REQUIRED_COLUMNS_MISSING';

        $companies = $company === 'ALL' ? self::COMPANIES : [$company];
        $report['schema_migrations'] = $this->probe(static function () use ($present): array {
            if (empty($present['migrations'])) return ['status' => 'TABLE_MISSING'];
            $rows = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')
                ->limit(8)->get(['migration', 'batch']);
            return ['status' => 'OK', 'recent' => $rows->map(static fn ($row): array => [
                'migration' => (string) $row->migration, 'batch' => (int) $row->batch,
            ])->all()];
        });

        $report['request_data'] = $this->probe(static function () use ($present, $companies): array {
            if (empty($present['pur_v2_requests']) || empty($present['pur_v2_purchase_orders'])) {
                return ['status' => 'TABLE_MISSING'];
            }
            $requests = DB::table('pur_v2_requests')->whereIn('company_code', $companies);
            $orders = DB::table('pur_v2_purchase_orders')->whereIn('company_code', $companies);
            $statusCounts = DB::table('pur_v2_requests')->whereIn('company_code', $companies)
                ->select('status')->selectRaw('COUNT(*) AS item_count')->groupBy('status')->get();
            $statuses = [];
            foreach ($statusCounts as $row) $statuses[(string) $row->status] = (int) $row->item_count;
            return [
                'status' => 'OK',
                'requests_total' => $requests->count(),
                'requests_number_old_prv2' => (clone $requests)->where('request_number', 'like', 'PRV2-%')->count(),
                'requests_number_old_reimburse' => (clone $requests)->where('request_number', 'like', 'RB-V2-%')->count(),
                'requests_number_compact_157' => (clone $requests)->where('request_number', 'regexp', '^157[0-9]{12}$')->count(),
                'requests_number_null' => (clone $requests)->whereNull('request_number')->count(),
                'purchase_orders_total' => $orders->count(),
                'purchase_orders_number_old' => (clone $orders)->where('order_number', 'like', 'PO-V2-%')->count(),
                'purchase_orders_number_compact_110' => (clone $orders)->where('order_number', 'regexp', '^110[0-9]{12}$')->count(),
                'request_status_counts' => $statuses,
            ];
        });

        $report['release_handoff'] = $this->probe(static function () use ($present, $companies): array {
            if (empty($present['pur_v2_requests']) || empty($present['pur_v2_finance_reviews'])
                || empty($present['pur_v2_disbursements']) || empty($present['pur_v2_goods_receipts'])) {
                return ['status' => 'TABLE_MISSING'];
            }
            $requests = DB::table('pur_v2_requests')->whereIn('company_code', $companies);
            return [
                'status' => 'OK',
                'requests_PO_ISSUED' => (clone $requests)->where('status', 'PO_ISSUED')->count(),
                'requests_FUNDS_RELEASED' => (clone $requests)->where('status', 'FUNDS_RELEASED')->count(),
                'requests_REIMBURSE' => (clone $requests)->where('mode', 'REIMBURSE')->count(),
                'finance_reviews_total' => DB::table('pur_v2_finance_reviews')
                    ->whereIn('request_id', (clone $requests)->select('id'))->count(),
                'disbursements_total' => DB::table('pur_v2_disbursements')
                    ->whereIn('company_code', $companies)->count(),
                'goods_receipts_total' => DB::table('pur_v2_goods_receipts')
                    ->whereIn('company_code', $companies)->count(),
            ];
        });

        $report['outlet_scope'] = $this->probe(static function () use ($present, $companies): array {
            if (empty($present['outlets']) || empty($present['finance_outlet_company_mappings'])) {
                return ['status' => 'TABLE_MISSING'];
            }
            $out = ['status' => 'OK', 'company_counts' => []];
            foreach ($companies as $code) {
                $base = DB::table('outlets AS o')
                    ->join('finance_outlet_company_mappings AS m', 'm.outlet_id', '=', 'o.id')
                    ->where('m.company_code', $code)->where('m.is_active', true)
                    ->where('o.is_active', true);
                $out['company_counts'][$code] = [
                    'active_mapped_all_types' => (clone $base)->distinct()->count('o.id'),
                    'active_mapped_type_outlet' => (clone $base)->where('o.type', 'outlet')->distinct()->count('o.id'),
                ];
            }
            return $out;
        });

        $report['bank_coa'] = $this->probe(static function () use ($present, $companies): array {
            if (empty($present['finance_treasury_accounts']) || empty($present['finance_v11_company_coas'])
                || empty($present['finance_chart_of_accounts'])) {
                return ['status' => 'TABLE_MISSING'];
            }
            $out = ['status' => 'OK', 'company_counts' => []];
            foreach ($companies as $code) {
                $ptCoa = DB::table('finance_v11_company_coas')->where('company_code', $code);
                $treasury = DB::table('finance_treasury_accounts')->where('company_code', $code)
                    ->where('account_type', 'BANK');
                $out['company_counts'][$code] = [
                    'v11_coa_total' => (clone $ptCoa)->count(),
                    'v11_coa_account_type_BANK' => (clone $ptCoa)->where('account_type', 'BANK')->count(),
                    'v11_coa_BANK_active_postable' => (clone $ptCoa)->where('account_type', 'BANK')
                        ->where('is_active', true)->where('is_postable', true)->count(),
                    'treasury_BANK_total' => (clone $treasury)->count(),
                    'treasury_BANK_active' => (clone $treasury)->where('is_active', true)->count(),
                    'treasury_BANK_valid_legacy_COA' => DB::table('finance_treasury_accounts AS t')
                        ->join('finance_chart_of_accounts AS c', 'c.id', '=', 't.finance_coa_id')
                        ->where('t.company_code', $code)->where('t.account_type', 'BANK')
                        ->where('t.is_active', true)->where('c.is_active', true)
                        ->where('c.is_postable', true)->where('c.is_header', false)->count(),
                ];
            }
            return $out;
        });

        $report['permission_catalog'] = $this->probe(static function () use ($present): array {
            if (empty($present['permissions']) || empty($present['access_menus'])) {
                return ['status' => 'TABLE_MISSING'];
            }
            $permissionNames = [
                'purchasing.fund_request.view',
                'purchasing.order_management.view',
                'purchasing.review_order.view',
                'purchasing.vendor.view',
                'purchasing_v2.approval.finance_reviewer.view',
                'purchasing_v2.approval.finance_reviewer.process',
                'purchasing_v2.approval.finance_approver.view',
                'purchasing_v2.approval.finance_approver.process',
            ];
            $web = DB::table('permissions')->where('guard_name', 'web')
                ->whereIn('name', $permissionNames)->pluck('name')->all();
            $matrixMenus = DB::table('access_menus')
                ->where(static function ($query): void {
                    $query->where('code', 'like', 'purchasing%')
                        ->orWhere('path', 'like', '%purchasing%');
                })
                ->orderBy('code')->limit(60)->get(['code', 'path', 'is_active', 'permission_view']);
            return [
                'status' => 'OK',
                'spatie_web_permission_present' => array_values($web),
                'spatie_web_permission_missing' => array_values(array_diff($permissionNames, $web)),
                'access_matrix_menu_catalog' => $matrixMenus->map(static fn ($row): array => [
                    'code' => (string) $row->code,
                    'path' => (string) $row->path,
                    'active' => (bool) $row->is_active,
                    'permission_view' => (string) ($row->permission_view ?? ''),
                ])->all(),
                'note' => 'Catalog presence is not an effective grant or HTTP authorization test.',
            ];
        });

        foreach (['schema_migrations', 'request_data', 'release_handoff', 'outlet_scope', 'bank_coa', 'permission_catalog'] as $section) {
            if (($report[$section]['status'] ?? '') === 'QUERY_FAILED') $warnings[] = 'PROBE_FAILED_'.$section;
        }
        if (($report['permission_catalog']['spatie_web_permission_missing'] ?? []) !== []) {
            $warnings[] = 'MATRIX_SPATIE_CATALOG_REVIEW';
        }
        if (($report['bank_coa']['company_counts'] ?? []) !== []) {
            foreach ($report['bank_coa']['company_counts'] as $code => $counts) {
                if (($counts['v11_coa_BANK_active_postable'] ?? 0) === 0) {
                    $warnings[] = 'NO_V11_POSTABLE_BANK_'.$code;
                }
            }
        }

        return $this->finish($report, $warnings, $blockers);
    }

    private function probe(callable $callback): array
    {
        try {
            return $callback();
        } catch (Throwable $error) {
            return ['status' => 'QUERY_FAILED', 'failure_class' => class_basename($error)];
        }
    }

    private function finish(array $report, array $warnings, array $blockers): int
    {
        $warnings = array_values(array_unique($warnings));
        $blockers = array_values(array_unique($blockers));
        $report['status'] = $blockers !== [] ? 'BLOCKED' : ($warnings !== [] ? 'REVIEW_REQUIRED' : 'READY_FOR_I01');
        $report['blockers'] = $blockers;
        $report['warnings'] = $warnings;
        $report['next_step'] = 'Review I00 JSON before I01; this command does not fix or grant permissions.';
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $this->line((string) json_encode($report, $flags));
        return (($blockers !== [] || ($warnings !== [] && (bool) $this->option('strict')))
            ? self::FAILURE : self::SUCCESS);
    }
}
