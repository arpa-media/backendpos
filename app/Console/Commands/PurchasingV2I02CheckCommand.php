<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Read-only production readiness check; does not seed, migrate, or write. */
final class PurchasingV2I02CheckCommand extends Command
{
    protected $signature = 'purchasing:v2-i02-check {--strict : Non-zero exit code if a sidecar table/column is missing} {--json : JSON output}';
    protected $description = 'Check ERP Purchasing V2 I02 sidecar schema (read only)';

    private const REQUIRED = [
        'pur_v2_requests' => [
            'id', 'request_number', 'external_source_key', 'legacy_fund_request_id', 'mode',
            'category_code', 'source_chamber', 'filter_chamber', 'approval_chamber',
            'scope_type', 'company_code', 'outlet_id', 'requester_user_id',
            'requester_name_snapshot', 'requester_nisj_snapshot', 'status',
            'lock_version', 'context_snapshot', 'submitted_at', 'closed_at',
        ],
        'pur_v2_request_items' => ['id', 'request_id', 'line_no', 'item_name', 'qty', 'uom', 'estimated_unit_price'],
        'pur_v2_approval_tasks' => ['id', 'request_id', 'step_code', 'round_no', 'status', 'assigned_role', 'decided_by_user_id'],
        'pur_v2_request_events' => [
            'id', 'request_id', 'sequence_no', 'action_code', 'from_status', 'to_status',
            'actor_user_id', 'idempotency_key', 'operation_fingerprint', 'occurred_at',
        ],
    ];

    public function handle(): int
    {
        $missing = [];
        try {
            foreach (self::REQUIRED as $table => $columns) {
                if (! Schema::hasTable($table)) {
                    $missing[$table] = ['(table missing)'];
                    continue;
                }
                foreach ($columns as $column) {
                    if (! Schema::hasColumn($table, $column)) {
                        $missing[$table][] = $column;
                    }
                }
            }
        } catch (Throwable $e) {
            $missing['connection'] = [$e->getMessage()];
        }

        $result = [
            'iteration' => 'I02',
            'schema_ready' => $missing === [],
            'missing' => $missing,
            'v2_enabled' => config('purchasing_v2.enabled', false) === true,
            'v2_writes_enabled' => config('purchasing_v2.writes_enabled', false) === true,
            'legacy_tables_modified_by_i02' => false,
            'cli_is_read_only' => true,
        ];
        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line('Purchasing V2 I02 sidecar: ' . ($result['schema_ready'] ? 'READY' : 'NOT READY'));
            foreach ($missing as $table => $columns) {
                $this->warn($table . ': ' . implode(', ', $columns));
            }
            $this->line('Feature enabled: ' . ($result['v2_enabled'] ? 'YES' : 'NO'));
            $this->line('Writes enabled: ' . ($result['v2_writes_enabled'] ? 'YES' : 'NO'));
        }
        return $missing === [] || ! $this->option('strict') ? self::SUCCESS : self::FAILURE;
    }
}
