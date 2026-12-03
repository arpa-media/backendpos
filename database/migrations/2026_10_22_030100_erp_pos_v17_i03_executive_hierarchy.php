<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        foreach (['finance_companies', 'v17_chambers', 'v17_user_company_memberships',
            'v17_user_company_chambers', 'access_levels', 'access_menus', 'access_portals'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException("V17-I03 membutuhkan {$table}; pasang I01 dan I02.");
            }
        }

        // One current CEO slot per legal company, enforced by the PRIMARY UNIQUE company key.
        // A replacement updates the same row; the append-only audit table keeps history.
        if (!Schema::hasTable('v17_company_ceos')) {
            Schema::create('v17_company_ceos', function (Blueprint $t): void {
                $t->string('company_code', 16)->primary();
                $t->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
                $t->boolean('is_active')->default(false);
                $t->foreignUlid('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamps();
                $t->foreign('company_code', 'v17_ceo_company_fk')->references('code')->on('finance_companies')->restrictOnDelete();
                $t->index(['user_id', 'is_active'], 'v17_ceo_actor_idx');
            });
        }
        if (!Schema::hasTable('v17_company_chamber_executives')) {
            Schema::create('v17_company_chamber_executives', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16);
                $t->string('chamber_code', 32);
                $t->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
                $t->boolean('is_active')->default(false);
                $t->foreignUlid('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamps();
                $t->unique(['company_code', 'chamber_code'], 'v17_exec_company_chamber_uq');
                $t->foreign('company_code', 'v17_exec_company_fk')->references('code')->on('finance_companies')->restrictOnDelete();
                $t->foreign('chamber_code', 'v17_exec_chamber_fk')->references('code')->on('v17_chambers')->restrictOnDelete();
                $t->index(['user_id', 'is_active'], 'v17_exec_actor_idx');
            });
        }
        if (!Schema::hasTable('v17_executive_hierarchy_audits')) {
            Schema::create('v17_executive_hierarchy_audits', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16);
                $t->string('position_type', 16); // CEO or CHAMBER
                $t->string('chamber_code', 32)->nullable();
                $t->foreignUlid('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
                $t->foreignUlid('old_user_id')->nullable()->constrained('users')->nullOnDelete();
                $t->foreignUlid('new_user_id')->nullable()->constrained('users')->nullOnDelete();
                $t->json('before_state')->nullable();
                $t->json('after_state')->nullable();
                $t->timestamp('created_at');
                $t->index(['company_code', 'created_at'], 'v17_exec_audit_company_idx');
            });
        }
        foreach (['v17.executive_hierarchy.view', 'v17.executive_hierarchy.manage'] as $name) {
            if (!DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->exists()) {
                DB::table('permissions')->insert(['name'=>$name, 'guard_name'=>'web', 'created_at'=>now(), 'updated_at'=>now()]);
            }
        }
        $portalId = DB::table('access_portals')->where('code', 'human-resource')->value('id');
        if (!$portalId) { throw new RuntimeException('Portal human-resource tidak ditemukan.'); }
        if (!DB::table('access_menus')->where('code', 'v17-executive-hierarchy')->exists()) {
            DB::table('access_menus')->insert([
                'id'=>(string) Str::ulid(), 'portal_id'=>$portalId,
                'code'=>'v17-executive-hierarchy', 'name'=>'V17 Executive Hierarchy',
                'path'=>'/user-management', 'sort_order'=>995,
                'permission_view'=>'v17.executive_hierarchy.view',
                'permission_create'=>null, 'permission_update'=>'v17.executive_hierarchy.manage',
                'permission_delete'=>null, 'is_active'=>true, 'created_at'=>now(), 'updated_at'=>now(),
            ]);
        }
    }

    public function down(): void
    {
        // Deliberately expand-only. Never drop hierarchy/audit or shared permissions on deployment rollback.
    }
};
