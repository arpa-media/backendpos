<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\PurchasingV2\FundRequestV2Contract;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Non-destructive baseline checker. No migration, seeding, posting, or reset. */
final class PurchasingV2I01AuditCommand extends Command
{
    protected $signature = 'purchasing:v2-i01-audit
        {--no-db : Run the source and route checks without connecting to DB}
        {--json : Output machine-readable JSON}
        {--strict : Fail if a required baseline component is missing}';

    protected $description = 'I01 read-only compatibility audit for Purchasing V2, Finance, GA and V17 Chambers.';

    private const CORE_TABLES = [
        'pur_fund_requests', 'pur_fund_request_items',
        'pur_fund_request_decisions', 'pur_document_events',
        'pur_purchase_orders', 'pur_goods_receipts',
    ];

    private const INTEGRATION_TABLES = [
        'pur_v18_ga_request_reviews', 'pur_reimburse_orders',
        'finance_companies', 'finance_outlet_company_mappings',
        'finance_journal_entries', 'finance_journal_entry_lines',
        'finance_treasury_accounts', 'finance_purchasing_postings',
        'v17_chambers', 'v17_user_company_memberships',
        'v17_user_company_chambers', 'ga_tickets',
        'stk_requests', 'fnb_os_requests', 'fnb_os_goods_receipts',
        'wh_v3_goods_receipts', 'access_menus', 'access_roles',
        'access_levels', 'permissions',
    ];

    private const REQUIRED_COLUMNS = [
        'pur_fund_requests' => [
            'id', 'request_number', 'request_type', 'chamber_code',
            'status', 'approval_route', 'source_key', 'created_by_user_id',
        ],
        'pur_fund_request_items' => [
            'fund_request_id', 'item_name', 'qty', 'uom_text',
            'estimated_unit_price',
        ],
        'pur_fund_request_decisions' => [
            'fund_request_id', 'actor_user_id', 'idempotency_key',
        ],
    ];

    private const REQUIRED_SOURCE_FILES = [
        'app/Services/Purchasing/FundRequestService.php',
        'app/Services/Purchasing/FundRequestApprovalPolicy.php',
        'app/Services/Purchasing/PurchasingOwnershipScopeService.php',
        'app/Services/Purchasing/V18FundRequestChamberAccess.php',
        'app/Services/Purchasing/V18FundRequestGaReviewService.php',
        'app/Services/Backoffice/V17ChamberAccessService.php',
        'app/Models/Purchasing/FundRequest.php',
        'app/Http/Controllers/Api/V1/Purchasing/FundRequestController.php',
    ];

    private const LEGACY_ROUTES = [
        'purchasing.fund-requests.index',
        'purchasing.fund-requests.store',
        'purchasing.fund-requests.show',
        'purchasing.fund-requests.submit',
        'purchasing.fund-requests.approve',
        'purchasing.fund-requests.reject',
        'purchasing.fund-requests.timeline',
    ];

    public function handle(): int
    {
        $missingFiles = array_values(array_filter(self::REQUIRED_SOURCE_FILES,
            static fn (string $path): bool => ! is_file(base_path($path))));
        $missingRoutes = array_values(array_filter(self::LEGACY_ROUTES,
            static fn (string $name): bool => ! Route::has($name)));
        $report = [
            'audit_version' => FundRequestV2Contract::VERSION,
            'read_only' => true,
            'v2_enabled' => (bool) config('purchasing_v2.enabled', false),
            'v2_writes_enabled' => (bool) config('purchasing_v2.writes_enabled', false),
            'source' => [
                'missing_required_files' => $missingFiles,
                'missing_legacy_routes' => $missingRoutes,
            ],
            'database' => ['checked' => false, 'missing_core_tables' => [],
                'missing_integration_tables' => [], 'missing_columns' => [],
                'missing_permissions' => [], 'error' => null],
        ];

        $dbFailed = false;
        if (! $this->option('no-db')) {
            $report['database']['checked'] = true;
            try {
                DB::connection()->getPdo();
                foreach (self::CORE_TABLES as $table) {
                    if (! Schema::hasTable($table)) {
                        $report['database']['missing_core_tables'][] = $table;
                    }
                }
                foreach (self::INTEGRATION_TABLES as $table) {
                    if (! Schema::hasTable($table)) {
                        $report['database']['missing_integration_tables'][] = $table;
                    }
                }
                foreach (self::REQUIRED_COLUMNS as $table => $columns) {
                    if (! Schema::hasTable($table)) {
                        continue;
                    }
                    foreach ($columns as $column) {
                        if (! Schema::hasColumn($table, $column)) {
                            $report['database']['missing_columns'][] = $table . '.' . $column;
                        }
                    }
                }
                if (Schema::hasTable('permissions')) {
                    $names = [
                        'purchasing.fund_request.view',
                        'purchasing.fund_request.create',
                        'purchasing.fund_request.submit',
                        'purchasing.fund_request.approve_executive',
                    ];
                    $existing = DB::table('permissions')->whereIn('name', $names)->pluck('name')->all();
                    $report['database']['missing_permissions'] = array_values(array_diff($names, $existing));
                }
            } catch (Throwable $e) {
                $report['database']['error'] = get_class($e) . ': ' . $e->getMessage();
                $dbFailed = true;
            }
        }

        $report['baseline_ok'] = $missingFiles === []
            && $missingRoutes === []
            && ! $dbFailed
            && $report['database']['missing_core_tables'] === []
            && $report['database']['missing_columns'] === [];
        $report['notes'] = [
            'This is not a runtime enablement or production deployment gate.',
            'The SQL dump is historical; use this command against a safe current DB connection.',
            'Missing optional integration tables may reflect un-applied historical patches.',
            'V18 gate currently excludes PURCHASING and EXECUTIVE from its recognized chambers.',
            'No finance posting, GR, transfer, migration, reset or new API is performed by I01.',
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->components->info('ERP Purchasing V2 — I01 Read-only Audit');
            $this->line('V2 runtime enabled: ' . ($report['v2_enabled'] ? 'YES (review config)' : 'NO (safe)'));
            $this->line('Source baseline: ' . ($report['baseline_ok'] ? 'OK' : 'CHECK REQUIRED'));
            foreach (['missing_required_files', 'missing_legacy_routes'] as $field) {
                if ($report['source'][$field] !== []) {
                    $this->warn($field . ': ' . implode(', ', $report['source'][$field]));
                }
            }
            foreach (['missing_core_tables', 'missing_integration_tables', 'missing_columns', 'missing_permissions'] as $field) {
                if ($report['database'][$field] !== []) {
                    $this->warn($field . ': ' . implode(', ', $report['database'][$field]));
                }
            }
            if ($report['database']['error']) {
                $this->error('Database audit failed: ' . $report['database']['error']);
            }
            $this->line('No mutations were performed.');
        }

        return $this->option('strict') && ! $report['baseline_ok'] ? self::FAILURE : self::SUCCESS;
    }
}
