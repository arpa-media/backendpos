<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * I06 only creates the Treasury mapping proposal/review ledger and Matrix
 * catalog. No initial grants, bank accounts, mappings, or GL rows are seeded.
 */
return new class extends Migration
{
    private const CODE = 'erp-ra-v1-i06-treasury-coa-mapping';
    private const PATH = '/finance/treasury-coa-mapping';
    private const VIEW = 'finance.treasury_coa_mapping.view';
    private const PROPOSE = 'finance.treasury_coa_mapping.propose';
    private const APPROVE = 'finance.treasury_coa_mapping.approve';

    public function up(): void
    {
        foreach (['finance_companies', 'finance_treasury_accounts', 'finance_chart_of_accounts',
            'users', 'access_portals', 'access_menus', 'permissions'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException('I06 SAFE_STOP: prerequisite absent ' . $table);
            }
        }
        $finance = DB::table('access_portals')->where('code', 'finance')
            ->where('is_active', true)->first(['id']);
        if (!$finance) throw new RuntimeException('I06 SAFE_STOP: Finance portal must be active.');
        $collision = DB::table('access_menus')->where('path', self::PATH)
            ->where('code', '<>', self::CODE)->exists();
        if ($collision) throw new RuntimeException('I06 SAFE_STOP: route is already owned by another menu.');
        $existing = DB::table('access_menus')->where('code', self::CODE)->first();
        if ($existing && ((string) $existing->portal_id !== (string) $finance->id
            || (string) $existing->path !== self::PATH
            || (string) $existing->permission_view !== self::VIEW
            || (string) $existing->permission_create !== self::PROPOSE
            || (string) $existing->permission_update !== self::APPROVE)) {
            throw new RuntimeException('I06 SAFE_STOP: conflicting Access Matrix catalog.');
        }

        if (!Schema::hasTable('erp_ra_v1_i06_treasury_bank_mappings')) {
            Schema::create('erp_ra_v1_i06_treasury_bank_mappings', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16);
                $t->char('treasury_account_id', 26);
                $t->char('canonical_coa_id', 26);
                $t->char('legacy_coa_id', 26);
                $t->string('coa_source', 64);
                $t->string('status', 16)->default('PROPOSED');
                $t->boolean('is_active')->default(false);
                $t->unsignedInteger('revision')->default(1);
                $t->char('bank_identity_digest', 64);
                $t->timestamp('bank_identity_attested_at');
                $t->string('evidence_reference', 180);
                $t->string('proposal_note', 500);
                $t->string('decision_note', 500)->nullable();
                $t->char('proposed_by_user_id', 26);
                $t->char('decided_by_user_id', 26)->nullable();
                $t->timestamp('decided_at')->nullable();
                $t->timestamps();
                $t->unique(['company_code', 'treasury_account_id'], 'erpravi06_company_bank_uq');
                $t->unique(['company_code', 'coa_source', 'canonical_coa_id'], 'erpravi06_company_coa_uq');
                $t->index(['company_code', 'status', 'is_active'], 'erpravi06_scope_status_idx');
                $t->foreign('company_code', 'erpravi06_company_fk')->references('code')->on('finance_companies')->restrictOnDelete();
                $t->foreign('treasury_account_id', 'erpravi06_bank_fk')->references('id')->on('finance_treasury_accounts')->restrictOnDelete();
                $t->foreign('legacy_coa_id', 'erpravi06_legacy_fk')->references('id')->on('finance_chart_of_accounts')->restrictOnDelete();
                $t->foreign('proposed_by_user_id', 'erpravi06_maker_fk')->references('id')->on('users')->restrictOnDelete();
                $t->foreign('decided_by_user_id', 'erpravi06_checker_fk')->references('id')->on('users')->restrictOnDelete();
            });
        }
        if (!Schema::hasTable('erp_ra_v1_i06_treasury_bank_mapping_events')) {
            Schema::create('erp_ra_v1_i06_treasury_bank_mapping_events', function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('mapping_id', 26);
                $t->string('action', 24);
                $t->unsignedInteger('revision');
                $t->json('safe_snapshot');
                $t->char('actor_user_id', 26);
                $t->timestamp('created_at')->useCurrent();
                $t->index(['mapping_id', 'created_at'], 'erpravi06_events_idx');
                $t->foreign('mapping_id', 'erpravi06_events_fk')->references('id')
                    ->on('erp_ra_v1_i06_treasury_bank_mappings')->restrictOnDelete();
                $t->foreign('actor_user_id', 'erpravi06_events_user_fk')->references('id')->on('users')->restrictOnDelete();
            });
        }
        foreach ([self::VIEW, self::PROPOSE, self::APPROVE] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        if (!$existing) {
            DB::table('access_menus')->insert([
                'id' => (string) Str::ulid(), 'portal_id' => $finance->id,
                'code' => self::CODE, 'name' => 'Mapping Treasury → CoA BANK PT',
                'path' => self::PATH, 'sort_order' => 25,
                'permission_view' => self::VIEW, 'permission_create' => self::PROPOSE,
                'permission_update' => self::APPROVE, 'permission_delete' => null,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Forward-only: deleting this ledger/menu would orphan live Matrix
        // assignments and destroy maker-checker financial audit evidence.
        throw new RuntimeException('I06 Treasury mapping audit is forward-only. Roll back code, not financial evidence.');
    }
};
