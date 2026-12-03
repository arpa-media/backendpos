<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** V20-I02: independent Outlet Shopping drafts/inbox; zero stock or finance mutations. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("V20-I02 requires Access Matrix table: {$table}");
            }
        }

        if (! Schema::hasTable('fnb_os_requests')) {
            Schema::create('fnb_os_requests', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('request_number', 48)->unique('fnb_os_req_number_uq');
                $table->string('outlet_id', 36)->index('fnb_os_req_outlet_idx');
                $table->string('client_request_key', 64);
                $table->date('request_date');
                $table->date('needed_date');
                $table->string('status', 32)->default('draft');
                $table->unsignedInteger('lock_version')->default(1);
                $table->string('payload_hash', 64);
                $table->text('notes')->nullable();
                $table->string('created_by_user_id', 36)->nullable();
                $table->string('updated_by_user_id', 36)->nullable();
                $table->string('submitted_by_user_id', 36)->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamps();
                $table->unique(['outlet_id', 'client_request_key'], 'fnb_os_req_client_uq');
                $table->index(['outlet_id', 'status', 'request_date'], 'fnb_os_req_filter_idx');
                $table->index(['status', 'submitted_at'], 'fnb_os_req_inbox_idx');
            });
        }

        if (! Schema::hasTable('fnb_os_request_items')) {
            Schema::create('fnb_os_request_items', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('request_id');
                $table->unsignedSmallInteger('line_no');
                $table->string('sku_id', 36);
                $table->string('sku_code_snapshot', 100);
                $table->string('sku_name_snapshot', 255);
                $table->string('uom_id', 36);
                $table->string('uom_code_snapshot', 50);
                $table->decimal('qty_uom', 18, 4);
                $table->decimal('conversion_factor_snapshot', 18, 8);
                $table->decimal('qty_base', 20, 4);
                $table->string('base_uom_id_snapshot', 36);
                $table->string('base_uom_code_snapshot', 50);
                $table->string('status', 32)->default('draft');
                $table->string('notes', 1000)->nullable();
                $table->timestamps();
                $table->unique(['request_id', 'line_no'], 'fnb_os_item_line_uq');
                $table->index('sku_id', 'fnb_os_item_sku_idx');
                $table->foreign('request_id', 'fnb_os_item_request_fk')
                    ->references('id')->on('fnb_os_requests')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('fnb_os_request_events')) {
            Schema::create('fnb_os_request_events', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('request_id');
                $table->string('event_code', 40);
                $table->string('actor_user_id', 36)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->index(['request_id', 'created_at'], 'fnb_os_event_timeline_idx');
                $table->foreign('request_id', 'fnb_os_event_request_fk')
                    ->references('id')->on('fnb_os_requests')->cascadeOnDelete();
            });
        }

        $now = now();
        $portalId = DB::table('access_portals')->where('code', 'inventory')->value('id');
        if (! $portalId) {
            throw new RuntimeException('V20-I02 requires existing Stock Inventory portal (inventory).');
        }
        $permissionNames = [
            'outlet_shopping.request.view',
            'outlet_shopping.request.create',
            'outlet_shopping.request.update',
            'outlet_shopping.request.delete',
        ];
        foreach ($permissionNames as $permission) {
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert([
                    'name' => $permission, 'guard_name' => 'web',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $code = 'v20-i02-inventory-outlet-shopping';
        $path = '/stock-inventory/outlet-shopping';
        $existing = DB::table('access_menus')->where('code', $code)->first();
        if ($existing && ((string) $existing->portal_id !== (string) $portalId || (string) $existing->path !== $path)) {
            throw new RuntimeException('V20-I02 Access Matrix menu conflicts with existing mapping.');
        }
        if (! $existing) {
            $requestSortOrder = DB::table('access_menus')
                ->where('portal_id', $portalId)->where('path', '/stock-inventory/request-stock')
                ->value('sort_order');
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => $portalId,
                'code' => $code, 'name' => 'Outlet Shopping', 'path' => $path,
                'sort_order' => $requestSortOrder === null ? 205 : ((int) $requestSortOrder + 1),
                'permission_view' => $permissionNames[0],
                'permission_create' => $permissionNames[1],
                'permission_update' => $permissionNames[2],
                'permission_delete' => $permissionNames[3],
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        // No role, user or PT grants: explicitly configure the Access Matrix.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Non-destructive by design: later FnB Purchase Orders and GR reference
        // these requests. Never silently erase operational data on rollback.
    }
};
