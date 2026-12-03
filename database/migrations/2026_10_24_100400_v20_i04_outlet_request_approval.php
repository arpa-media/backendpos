<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** V20-I04: one immutable final decision per submitted Outlet Shopping Request. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions', 'fnb_os_requests',
            'fnb_os_request_items', 'fnb_os_request_events', 'fnb_os_suppliers'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("V20-I04 requires table {$table} (apply V20-I01..I03 first).");
            }
        }

        if (! Schema::hasTable('fnb_os_request_decisions')) {
            Schema::create('fnb_os_request_decisions', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('request_id');
                $table->string('outlet_id', 36);
                $table->string('decision_code', 32);
                $table->string('decision_key', 64);
                $table->string('intent_hash', 64);
                $table->text('notes')->nullable();
                $table->string('decided_by_user_id', 36)->nullable();
                $table->timestamp('decided_at');
                $table->timestamps();
                $table->unique('request_id', 'fnb_os_dec_request_uq');
                $table->index(['outlet_id', 'decision_code', 'decided_at'], 'fnb_os_dec_report_idx');
                $table->foreign('request_id', 'fnb_os_dec_request_fk')
                    ->references('id')->on('fnb_os_requests')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('fnb_os_request_decision_items')) {
            Schema::create('fnb_os_request_decision_items', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('decision_id');
                $table->ulid('request_item_id');
                $table->string('sku_id', 36);
                $table->string('uom_id_snapshot', 36);
                $table->decimal('requested_qty_uom_snapshot', 18, 4);
                $table->decimal('approved_qty_uom', 18, 4);
                $table->decimal('conversion_factor_snapshot', 18, 8);
                $table->decimal('approved_qty_base', 20, 4);
                $table->string('decision_code', 32);
                $table->string('supplier_id', 36)->nullable();
                $table->string('supplier_name_snapshot', 180)->nullable();
                $table->text('supplier_address_snapshot')->nullable();
                $table->string('supplier_pic_snapshot', 150)->nullable();
                $table->string('supplier_phone_snapshot', 20)->nullable();
                $table->string('supplier_email_snapshot', 190)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->unique('request_item_id', 'fnb_os_dec_item_unique');
                $table->index(['decision_id', 'supplier_id'], 'fnb_os_dec_item_supplier_idx');
                $table->foreign('decision_id', 'fnb_os_dec_item_dec_fk')
                    ->references('id')->on('fnb_os_request_decisions')->restrictOnDelete();
                $table->foreign('request_item_id', 'fnb_os_dec_item_request_fk')
                    ->references('id')->on('fnb_os_request_items')->restrictOnDelete();
            });
        }

        $portalId = DB::table('access_portals')->where('code', 'outlet-shopping')->value('id');
        if (! $portalId) {
            throw new RuntimeException('V20-I04 requires V20-I01 Outlet Shopping portal.');
        }
        $permissions = [
            'outlet_shopping.approval.view',
            'outlet_shopping.approval.approve',
            'outlet_shopping.approval.reject',
        ];
        $now = now();
        foreach ($permissions as $permission) {
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert([
                    'name' => $permission, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $code = 'v20-i04-fnb-outlet-requests';
        $path = '/fnb-purchasing/outlet-shopping/outlet-requests';
        $existing = DB::table('access_menus')->where('code', $code)->first();
        if ($existing && ((string) $existing->portal_id !== (string) $portalId
            || (string) $existing->path !== $path)) {
            throw new RuntimeException('V20-I04 Access Matrix Outlet Request menu conflicts with existing mapping.');
        }
        if (! $existing) {
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => $portalId,
                'code' => $code, 'name' => 'Outlet Request', 'path' => $path,
                'sort_order' => 30,
                'permission_view' => $permissions[0],
                'permission_create' => null,
                // Access Matrix Edit means Approve; Delete means Reject All.
                'permission_update' => $permissions[1],
                'permission_delete' => $permissions[2],
                'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        // Default deny. No access_role_* / Spatie role grants.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Non-destructive: supplier/approval records are part of order audit chain.
    }
};
