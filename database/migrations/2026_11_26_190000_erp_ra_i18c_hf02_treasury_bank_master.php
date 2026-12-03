<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Add only audit + explicit Finance Matrix catalog. No auto-grants or bank backfill. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['finance_treasury_accounts', 'finance_v11_company_coas',
            'finance_v11_i10_coa_gl_bridges', 'access_portals', 'access_menus'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException("HF02 missing {$table}");
        }
        if (!Schema::hasTable('erp_ra_i18c_hf02_treasury_bank_audits')) {
            Schema::create('erp_ra_i18c_hf02_treasury_bank_audits', static function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->char('treasury_account_id', 26)->index();
                $table->string('company_code', 16)->index();
                $table->string('action', 30);
                $table->char('actor_user_id', 26)->nullable();
                $table->json('before_value')->nullable();
                $table->json('after_value')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['treasury_account_id', 'created_at'], 'ra_i18c_hf02_bank_event_idx');
            });
        }
        foreach (['view', 'create', 'update', 'delete'] as $action) {
            Permission::findOrCreate('finance.treasury_bank.'.$action, 'web');
        }
        DB::transaction(static function (): void {
            $portal = DB::table('access_portals')->where('code', 'finance')
                ->where('is_active', true)->lockForUpdate()->first(['id']);
            if (!$portal) throw new RuntimeException('Finance portal missing/inactive');
            $code = 'finance-treasury-bank-master';
            $existing = DB::table('access_menus')->where('code', $code)->lockForUpdate()->first();
            $permission = [
                'permission_view' => 'finance.treasury_bank.view',
                'permission_create' => 'finance.treasury_bank.create',
                'permission_update' => 'finance.treasury_bank.update',
                'permission_delete' => 'finance.treasury_bank.delete',
            ];
            if ($existing) {
                if ((string) $existing->portal_id !== (string) $portal->id
                    || (string) $existing->path !== '/finance/treasury-banks'
                    || !(bool) $existing->is_active) throw new RuntimeException('Treasury Bank menu collision');
                foreach ($permission as $field => $name) {
                    if ((string) $existing->{$field} !== $name) throw new RuntimeException('Menu permission drift '.$field);
                }
                return;
            }
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => (string) $portal->id,
                'code' => $code, 'name' => 'Treasury Bank Management',
                'path' => '/finance/treasury-banks', 'sort_order' => 69,
                'permission_view' => $permission['permission_view'],
                'permission_create' => $permission['permission_create'],
                'permission_update' => $permission['permission_update'],
                'permission_delete' => $permission['permission_delete'],
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Keep bank master catalog, grants and immutable audit history on rollback.
    }
};
