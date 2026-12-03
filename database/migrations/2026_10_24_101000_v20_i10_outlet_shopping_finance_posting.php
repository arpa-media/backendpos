<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** V20-I10: explicit per-PT/outlet accounting policy and immutable posting audit. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['fnb_os_po_finance_outbox', 'fnb_os_gr_finance_outbox',
            'fnb_os_purchase_orders', 'fnb_os_goods_receipts', 'fnb_os_gr_batches',
            'stk_goods_receipts', 'stk_goods_receipt_items', 'stk_inventory_movements',
            'finance_general_postings', 'finance_general_posting_journals',
            'finance_journal_entries', 'finance_chart_of_accounts',
            'finance_outlet_company_mappings', 'access_portals', 'access_menus', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException("V20-I10 needs {$table}; apply V20-I01..I09 and Finance Unified Posting first.");
        }

        if (! Schema::hasTable('fnb_os_finance_account_mappings')) {
            Schema::create('fnb_os_finance_account_mappings', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('company_code', 12);
                $table->string('outlet_id', 36);
                $table->string('transit_account_id', 36);
                $table->string('ap_account_id', 36);
                $table->string('inventory_account_id', 36);
                $table->string('marking', 16)->default('MARKING');
                $table->boolean('is_active')->default(true);
                $table->string('updated_by_user_id', 36)->nullable();
                $table->timestamps();
                $table->unique(['company_code', 'outlet_id'], 'os_fin_map_company_outlet_uq');
                $table->index(['outlet_id', 'is_active'], 'os_fin_map_scope_idx');
            });
        }

        foreach (['fnb_os_po_finance_outbox', 'fnb_os_gr_finance_outbox'] as $source) {
            $missing = array_values(array_filter([
                'finance_general_posting_id', 'posting_amount_idr', 'last_error',
                'mapping_snapshot', 'posted_at', 'reversed_at',
            ], static fn (string $column) => ! Schema::hasColumn($source, $column)));
            if ($missing) Schema::table($source, function (Blueprint $table) use ($missing): void {
                if (in_array('finance_general_posting_id', $missing, true)) $table->string('finance_general_posting_id', 36)->nullable();
                if (in_array('posting_amount_idr', $missing, true)) $table->decimal('posting_amount_idr', 20, 2)->nullable();
                if (in_array('last_error', $missing, true)) $table->text('last_error')->nullable();
                if (in_array('mapping_snapshot', $missing, true)) $table->json('mapping_snapshot')->nullable();
                if (in_array('posted_at', $missing, true)) $table->timestamp('posted_at')->nullable();
                if (in_array('reversed_at', $missing, true)) $table->timestamp('reversed_at')->nullable();
            });
        }

        if (! Schema::hasTable('fnb_os_finance_audit_logs')) {
            Schema::create('fnb_os_finance_audit_logs', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('source_kind', 8);
                $table->string('source_id', 36);
                $table->string('outlet_id', 36);
                $table->string('event_code', 48);
                $table->string('previous_status', 24);
                $table->string('new_status', 24);
                $table->string('actor_user_id', 36)->nullable();
                $table->text('reason')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->index(['source_kind', 'source_id'], 'os_fin_audit_source_idx');
            });
        }

        $portalId = DB::table('access_portals')->where('code', 'outlet-shopping')->value('id');
        if (! $portalId) throw new RuntimeException('Outlet Shopping portal from V20-I01 missing.');
        $now = now();
        foreach (['outlet_shopping.finance.view', 'outlet_shopping.finance.retry',
            'outlet_shopping.finance.manage', 'outlet_shopping.finance.reverse'] as $permission) {
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert(['name' => $permission, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now]);
            }
        }
        $code = 'v20-i10-fnb-finance-posting';
        $path = '/fnb-purchasing/outlet-shopping/finance-posting';
        $existing = DB::table('access_menus')->where('code', $code)->first();
        if ($existing && ((string) $existing->portal_id !== (string) $portalId || (string) $existing->path !== $path)) {
            throw new RuntimeException('V20-I10 Finance Access Matrix conflicts with existing menu.');
        }
        if (! $existing) DB::table('access_menus')->insert([
            'id' => (string) Str::ulid(), 'portal_id' => $portalId,
            'code' => $code, 'name' => 'Posting Finance', 'path' => $path,
            'sort_order' => 70,
            'permission_view' => 'outlet_shopping.finance.view',
            'permission_create' => 'outlet_shopping.finance.retry',
            'permission_update' => 'outlet_shopping.finance.manage',
            'permission_delete' => 'outlet_shopping.finance.reverse',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        // Zero implicit user grants; permissions are assigned in Access Matrix.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Reversal is a separate accounting operation; never erase Finance history on rollback.
    }
};
