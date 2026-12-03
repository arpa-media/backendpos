<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** V20-I03: FnB Outlet Shopping supplier master; entirely additive. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions'] as $required) {
            if (! Schema::hasTable($required)) {
                throw new RuntimeException("V20-I03 requires Access Matrix table {$required}");
            }
        }
        $portalId = DB::table('access_portals')->where('code', 'outlet-shopping')->value('id');
        if (! $portalId) {
            throw new RuntimeException('V20-I03 requires V20-I01 outlet-shopping portal migration.');
        }

        if (! Schema::hasTable('fnb_os_suppliers')) {
            Schema::create('fnb_os_suppliers', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('outlet_id', 36);
                $table->string('name', 180);
                $table->string('name_key', 180);
                $table->text('address_or_notes')->nullable();
                $table->string('pic_name', 150);
                $table->string('whatsapp_raw', 64);
                // wa.me expects international digits only, without +.
                $table->string('whatsapp_digits', 20);
                $table->string('email', 190)->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('lock_version')->default(1);
                $table->string('client_create_key', 64);
                $table->string('create_payload_hash', 64);
                $table->string('created_by_user_id', 36)->nullable();
                $table->string('updated_by_user_id', 36)->nullable();
                $table->string('deactivated_by_user_id', 36)->nullable();
                $table->timestamp('deactivated_at')->nullable();
                $table->timestamps();
                $table->unique(['outlet_id', 'name_key'], 'fnb_os_sup_outlet_name_uq');
                $table->unique(['outlet_id', 'client_create_key'], 'fnb_os_sup_create_key_uq');
                $table->index(['outlet_id', 'is_active', 'name'], 'fnb_os_sup_filter_idx');
            });
        }

        if (! Schema::hasTable('fnb_os_supplier_events')) {
            Schema::create('fnb_os_supplier_events', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->ulid('supplier_id');
                $table->string('actor_user_id', 36)->nullable();
                $table->string('event_code', 40);
                $table->json('before_snapshot')->nullable();
                $table->json('after_snapshot')->nullable();
                $table->timestamps();
                $table->index(['supplier_id', 'created_at'], 'fnb_os_sup_event_time_idx');
                $table->foreign('supplier_id', 'fnb_os_sup_event_fk')
                    ->references('id')->on('fnb_os_suppliers')->restrictOnDelete();
            });
        }

        $permissions = [
            'outlet_shopping.supplier.view',
            'outlet_shopping.supplier.create',
            'outlet_shopping.supplier.update',
            'outlet_shopping.supplier.deactivate',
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

        $code = 'v20-i03-outlet-shopping-suppliers';
        $path = '/fnb-purchasing/outlet-shopping/suppliers';
        $row = DB::table('access_menus')->where('code', $code)->first();
        if ($row && ((string) $row->portal_id !== (string) $portalId || (string) $row->path !== $path)) {
            throw new RuntimeException('V20-I03 Access Matrix supplier menu conflicts with existing mapping.');
        }
        if (! $row) {
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => $portalId,
                'code' => $code, 'name' => 'Supplier', 'path' => $path,
                'sort_order' => 20,
                'permission_view' => $permissions[0],
                'permission_create' => $permissions[1],
                'permission_update' => $permissions[2],
                // Delete action is a soft deactivation, not a row delete.
                'permission_delete' => $permissions[3],
                'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        // Role/user grants stay unchanged; all new supplier access is opt-in.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Deliberate non-destructive rollback: future requests, PO and GR may
        // reference suppliers and their historical contact snapshots.
    }
};
