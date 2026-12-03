<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Additive spoil EVIDENCE and stock variance menu, no ledger or GL change. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['stk_stock_opnames', 'stk_stock_opname_items', 'stk_skus',
            'cogs_sale_consumptions', 'cogs_sale_consumption_items',
            'cogs_v10_i06_outlet_rollouts', 'access_portals', 'access_menus',
            'permissions', 'access_role_menu_permissions', 'access_role_portal_permissions'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException('ERP V10 I08 missing prerequisite '.$table);
        }
        $evidence = 'cogs_v10_i08_spoil_evidences';
        $audit = 'cogs_v10_i08_spoil_audits';
        // MySQL DDL is not transactional: a failed prior attempt may have created
        // the evidence table before the audit-table definition raised an error.
        // Resume only when the existing evidence table has the expected columns.
        if (Schema::hasTable($audit) && ! Schema::hasTable($evidence)) {
            throw new RuntimeException('I08 orphan audit schema: manual review required.');
        }
        if (! Schema::hasTable($evidence)) {
            Schema::create($evidence, static function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('outlet_id');
                $table->ulid('stock_opname_id');
                $table->ulid('sku_id');
                $table->date('business_date');
                $table->decimal('quantity_base', 24, 8);
                $table->string('source_key', 120);
                $table->string('source_note', 300)->default('');
                $table->string('status', 16)->default('active');
                $table->ulid('created_by_user_id')->nullable();
                $table->ulid('cancelled_by_user_id')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancel_reason', 300)->nullable();
                $table->timestamps();
                $table->unique(['outlet_id', 'source_key'], 'cv10i08_spoil_source_uq');
                $table->index(['stock_opname_id', 'sku_id', 'status'], 'cv10i08_spoil_anchor_ix');
                $table->foreign('stock_opname_id', 'cv10i08_opname_fk')->references('id')->on('stk_stock_opnames')->restrictOnDelete();
                $table->foreign('sku_id', 'cv10i08_sku_fk')->references('id')->on('stk_skus')->restrictOnDelete();
            });
        }
        foreach (['id', 'outlet_id', 'stock_opname_id', 'sku_id', 'business_date',
            'quantity_base', 'source_key', 'source_note', 'status', 'created_by_user_id',
            'cancelled_by_user_id', 'cancelled_at', 'cancel_reason', 'created_at', 'updated_at'] as $column) {
            if (! Schema::hasColumn($evidence, $column)) {
                throw new RuntimeException("I08 incompatible evidence schema: {$evidence}.{$column}");
            }
        }
        if (! Schema::hasTable($audit)) {
            Schema::create($audit, static function (Blueprint $table) use ($evidence): void {
                $table->ulid('id')->primary();
                $table->ulid('spoil_evidence_id');
                $table->string('action', 24);
                $table->ulid('actor_user_id')->nullable();
                $table->json('payload');
                $table->timestamp('created_at');
                $table->foreign('spoil_evidence_id', 'cv10i08_spoil_fk')->references('id')->on($evidence)->restrictOnDelete();
                $table->index(['spoil_evidence_id', 'created_at'], 'cv10i08_spoil_audit_ix');
            });
        }
        foreach (['id', 'spoil_evidence_id', 'action', 'actor_user_id', 'payload', 'created_at'] as $column) {
            if (! Schema::hasColumn($audit, $column)) {
                throw new RuntimeException("I08 incompatible audit schema: {$audit}.{$column}");
            }
        }
        DB::transaction(static function (): void {
            $portal = DB::table('access_portals')->where('code', 'cogs')->where('is_active', true)->first();
            if (! $portal) throw new RuntimeException('I08 requires I01 COGS portal.');
            $now = now();
            foreach (['view', 'create', 'delete'] as $action) {
                $name = 'v10.cogs.stock_variance.'.$action;
                if (! DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert(['name' => $name, 'guard_name' => 'web',
                        'created_at' => $now, 'updated_at' => $now]);
                }
            }
            $code = 'erp-v10-cogs-stock-variance';
            $menu = DB::table('access_menus')->where('code', $code)->first();
            if ($menu && ((string) $menu->portal_id !== (string) $portal->id
                || (string) $menu->path !== '/portal/cogs/stock-variance'
                || (string) $menu->permission_view !== 'v10.cogs.stock_variance.view'
                || (string) $menu->permission_create !== 'v10.cogs.stock_variance.create'
                || (string) $menu->permission_delete !== 'v10.cogs.stock_variance.delete'
                || ! (bool) $menu->is_active)) {
                throw new RuntimeException('I08 Stock Variance Access Matrix menu collision.');
            }
            if (! $menu) {
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(), 'portal_id' => (string) $portal->id,
                    'code' => $code, 'name' => 'Stock Variance',
                    'path' => '/portal/cogs/stock-variance', 'sort_order' => 50,
                    'permission_view' => 'v10.cogs.stock_variance.view',
                    'permission_create' => 'v10.cogs.stock_variance.create',
                    'permission_update' => null,
                    'permission_delete' => 'v10.cogs.stock_variance.delete',
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Immutable audit data and permissions must not be dropped by patch rollback.
    }
};
