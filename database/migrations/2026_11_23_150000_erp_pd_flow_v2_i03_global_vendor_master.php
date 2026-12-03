<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/** Standalone global vendor register; never alters legacy suppliers or PRv2 requests. */
return new class extends Migration {
    private const MENU = 'purchasing-vendor-master';
    private const PATH = '/purchasing/vendors';
    private const PREFIX = 'purchasing.vendor';

    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'permissions'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("I03 requires {$table}; SAFE STOP.");
        }
        $portal = DB::table('access_portals')->where('code', 'purchasing')->where('is_active', true)->first();
        if (!$portal) throw new RuntimeException('I03 active purchasing portal missing; SAFE STOP.');

        $old = DB::table('access_menus')->where('code', self::MENU)->first();
        if ($old && ((string)$old->portal_id !== (string)$portal->id
            || (string)$old->path !== self::PATH
            || (string)$old->permission_view !== self::PREFIX.'.view'
            || (string)$old->permission_create !== self::PREFIX.'.create'
            || (string)$old->permission_update !== self::PREFIX.'.update'
            || (string)$old->permission_delete !== self::PREFIX.'.delete')) {
            throw new RuntimeException('I03 Vendor Access Matrix collision; SAFE STOP.');
        }
        if (!$old && DB::table('access_menus')->where('path', self::PATH)->exists()) {
            throw new RuntimeException('I03 Vendor route already belongs to another menu; SAFE STOP.');
        }
        foreach (['pd_v2_vendors', 'pd_v2_vendor_events'] as $table) {
            if (Schema::hasTable($table)) {
                throw new RuntimeException("I03 table {$table} already exists; inspect before migration; SAFE STOP.");
            }
        }

        Schema::create('pd_v2_vendors', static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->char('vendor_key', 64)->unique('pdv3_vendor_key_uq');
            $table->string('name', 180);
            $table->text('address')->nullable();
            $table->string('pic_name', 120)->nullable();
            $table->string('whatsapp', 32)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('bank_name', 120)->nullable();
            $table->text('bank_account_ciphertext')->nullable();
            $table->char('bank_account_last4', 4)->nullable();
            $table->char('bank_account_fingerprint', 64)->nullable()->unique('pdv3_bank_fp_uq');
            $table->string('bank_account_holder', 180)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->ulid('created_by_user_id');
            $table->ulid('updated_by_user_id');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index(['is_active', 'name'], 'pdv3_active_name_idx');
        });

        Schema::create('pd_v2_vendor_events', static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('vendor_id')->index('pdv3_event_vendor_idx');
            $table->string('event_type', 16);
            $table->unsignedInteger('from_version')->nullable();
            $table->unsignedInteger('to_version');
            $table->json('before_safe')->nullable();
            $table->json('after_safe');
            $table->ulid('actor_user_id');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['vendor_id', 'to_version'], 'pdv3_event_version_uq');
        });

        DB::transaction(static function () use ($portal): void {
            $now = now();
            foreach (['view', 'create', 'update', 'delete'] as $action) {
                $permission = self::PREFIX.'.'.$action;
                if (!DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                    DB::table('permissions')->insert([
                        'name' => $permission, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
            if (!DB::table('access_menus')->where('code', self::MENU)->exists()) {
                DB::table('access_menus')->insert([
                    'id' => (string)Str::ulid(), 'portal_id' => $portal->id,
                    'code' => self::MENU, 'name' => 'List Vendor', 'path' => self::PATH,
                    'sort_order' => 38,
                    'permission_view' => self::PREFIX.'.view',
                    'permission_create' => self::PREFIX.'.create',
                    'permission_update' => self::PREFIX.'.update',
                    'permission_delete' => self::PREFIX.'.delete',
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            // No role/user/level Spatie pivots or Access Matrix grants are created.
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Never drop vendor records, audit events or administrator Matrix grants.
        // Safe retirement requires a separately approved data-migration plan.
    }
};
