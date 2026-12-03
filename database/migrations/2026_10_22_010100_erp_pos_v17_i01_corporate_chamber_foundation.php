<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        foreach (['users', 'access_roles', 'access_levels', 'finance_companies'] as $required) {
            if (! Schema::hasTable($required)) {
                throw new RuntimeException("V17-I01 membutuhkan tabel {$required}; jalankan migrasi baseline terlebih dahulu.");
            }
        }

        $codes = DB::table('finance_companies')->whereIn('code', ['BKJB', 'MDMF', 'APB'])->pluck('code')->all();
        foreach (['BKJB', 'MDMF', 'APB'] as $code) {
            if (! in_array($code, $codes, true)) {
                throw new RuntimeException("V17-I01: company {$code} tidak ada di finance_companies; periksa master PT sebelum migrasi.");
            }
        }

        if (! Schema::hasTable('v17_business_groups')) {
            Schema::create('v17_business_groups', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('code', 24)->unique();
                $table->string('name', 120);
                $table->string('landing_path', 160);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('v17_business_group_companies')) {
            Schema::create('v17_business_group_companies', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('group_code', 24);
                $table->string('company_code', 16)->unique('v17_group_company_unique');
                $table->timestamps();
                $table->foreign('group_code', 'v17_group_company_group_fk')
                    ->references('code')->on('v17_business_groups')->restrictOnDelete();
                $table->foreign('company_code', 'v17_group_company_company_fk')
                    ->references('code')->on('finance_companies')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('v17_chambers')) {
            Schema::create('v17_chambers', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('code', 32)->unique();
                $table->string('name', 120);
                $table->string('landing_path', 160);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('v17_group_chambers')) {
            Schema::create('v17_group_chambers', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('group_code', 24);
                $table->string('chamber_code', 32);
                $table->timestamps();
                $table->unique(['group_code', 'chamber_code'], 'v17_group_chamber_unique');
                $table->foreign('group_code', 'v17_group_chamber_group_fk')
                    ->references('code')->on('v17_business_groups')->restrictOnDelete();
                $table->foreign('chamber_code', 'v17_group_chamber_chamber_fk')
                    ->references('code')->on('v17_chambers')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('v17_user_company_memberships')) {
            Schema::create('v17_user_company_memberships', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('company_code', 16);
                $table->boolean('is_active')->default(true);
                $table->date('effective_from')->nullable();
                $table->date('effective_to')->nullable();
                $table->foreignUlid('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['user_id', 'company_code'], 'v17_membership_user_company_uq');
                $table->index(['company_code', 'is_active'], 'v17_membership_company_active_idx');
                $table->foreign('company_code', 'v17_membership_company_fk')
                    ->references('code')->on('finance_companies')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('v17_user_company_chambers')) {
            Schema::create('v17_user_company_chambers', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('membership_id')->constrained('v17_user_company_memberships')->cascadeOnDelete();
                $table->string('chamber_code', 32);
                $table->foreignUlid('access_role_id')->nullable()->constrained('access_roles')->nullOnDelete();
                $table->foreignUlid('access_level_id')->nullable()->constrained('access_levels')->nullOnDelete();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['membership_id', 'chamber_code'], 'v17_member_chamber_unique');
                $table->foreign('chamber_code', 'v17_member_chamber_code_fk')
                    ->references('code')->on('v17_chambers')->restrictOnDelete();
            });
        }

        $now = now();
        foreach ([
            ['TKJ', 'TKJ', '/portal', 10],
            ['WAREHOUSE', 'Warehouse', '/warehouse', 20],
        ] as [$code, $name, $landing, $sort]) {
            if (! DB::table('v17_business_groups')->where('code', $code)->exists()) {
                DB::table('v17_business_groups')->insert([
                    'id' => (string) Str::ulid(), 'code' => $code, 'name' => $name, 'landing_path' => $landing,
                    'sort_order' => $sort, 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        foreach (['BKJB' => 'TKJ', 'MDMF' => 'TKJ', 'APB' => 'WAREHOUSE'] as $company => $group) {
            // Seed only when absent. Existing operator edits are never silently overwritten.
            if (! DB::table('v17_business_group_companies')->where('company_code', $company)->exists()) {
                DB::table('v17_business_group_companies')->insert([
                    'id' => (string) Str::ulid(), 'group_code' => $group,
                    'company_code' => $company, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        foreach ([
            ['OPERASIONAL', 'Operasional', '/portal/operational/dashboard', 10],
            ['HUMAN_RESOURCE', 'Human Resources', '/portal/human-resource/dashboard', 20],
            ['FINANCE', 'Finance', '/portal/finance', 30],
            ['GENERAL_AFFAIR', 'General Affair', '/portal/general-affair/dashboard', 40],
            ['PURCHASING', 'Purchasing & Procurement', '/portal/purchasing/dashboard', 50],
            ['BRAND', 'Brand', '/customers', 60],
            ['EXECUTIVE', 'Executive', '/owner-overview', 70],
        ] as [$code, $name, $landing, $sort]) {
            if (! DB::table('v17_chambers')->where('code', $code)->exists()) {
                DB::table('v17_chambers')->insert([
                    'id' => (string) Str::ulid(), 'code' => $code, 'name' => $name, 'landing_path' => $landing,
                    'sort_order' => $sort, 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            if (! DB::table('v17_group_chambers')->where('group_code', 'TKJ')->where('chamber_code', $code)->exists()) {
                DB::table('v17_group_chambers')->insert([
                    'id' => (string) Str::ulid(), 'group_code' => 'TKJ',
                    'chamber_code' => $code, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Explicit rollback only. DO NOT run migrate:rollback in production without exporting V17 memberships.
        Schema::dropIfExists('v17_user_company_chambers');
        Schema::dropIfExists('v17_user_company_memberships');
        Schema::dropIfExists('v17_group_chambers');
        Schema::dropIfExists('v17_chambers');
        Schema::dropIfExists('v17_business_group_companies');
        Schema::dropIfExists('v17_business_groups');
    }
};
