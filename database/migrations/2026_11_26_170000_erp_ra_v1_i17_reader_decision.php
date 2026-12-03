<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

return new class extends Migration {
    public function up(): void
    {
        foreach (['users','access_portals','access_menus','access_role_menu_permissions',
            'access_role_portal_permissions','finance_v11_i10_coa_gl_bridges',
            'finance_general_postings'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('I17 requires '.$table);
        }
        $portal = DB::table('access_portals')->where('code', 'finance')->where('is_active', true)->first(['id']);
        if (!$portal) throw new RuntimeException('I17 Finance portal missing.');
        $code = 'finance-i17-reader-cutover'; $route = '/finance/report-reader-cutover';
        $permission = 'finance.reader_cutover.';
        $old = DB::table('access_menus')->where('code', $code)->first();
        if ($old && ((string) $old->portal_id !== (string) $portal->id
            || (string) $old->path !== $route || (string) $old->permission_view !== $permission.'view')) {
            throw new RuntimeException('I17 Access Matrix menu collision.');
        }
        if (DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('path', $route)->where('code', '!=', $code)->exists()) {
            throw new RuntimeException('I17 Access Matrix path collision.');
        }
        if (!Schema::hasTable('erp_ra_i17_reader_decisions')) {
            Schema::create('erp_ra_i17_reader_decisions', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->string('company_code', 16)->unique();
                $t->date('date_from'); $t->date('date_to');
                $t->string('marking', 16);
                $t->string('status', 24)->default('PREPARED')->index();
                $t->char('parity_fingerprint', 64);
                $t->char('source_fingerprint', 64);
                $t->char('backup_sha256', 64);
                $t->char('uat_sha256', 64);
                $t->json('uat_checklist');
                $t->string('evidence_reference', 160);
                $t->char('prepared_by_user_id', 26);
                $t->char('prepared_by_access_role_id', 26);
                $t->timestamp('prepared_at');
                $t->char('approved_by_user_id', 26)->nullable();
                $t->char('approved_by_access_role_id', 26)->nullable();
                $t->string('deployment_reference', 160)->nullable();
                $t->timestamp('approved_at')->nullable();
                $t->timestamp('expires_at')->nullable();
                $t->char('disabled_by_user_id', 26)->nullable();
                $t->string('disable_reason', 250)->nullable();
                $t->timestamp('disabled_at')->nullable();
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('erp_ra_i17_reader_events')) {
            Schema::create('erp_ra_i17_reader_events', static function (Blueprint $t): void {
                $t->ulid('id')->primary();
                $t->char('decision_id', 26)->index();
                $t->string('company_code', 16)->index();
                $t->string('action', 30);
                $t->char('actor_user_id', 26);
                $t->char('evidence_sha256', 64)->nullable();
                $t->timestamp('created_at');
            });
        }
        foreach (['view','prepare','activate'] as $action) Permission::findOrCreate($permission.$action, 'web');
        if (!$old) DB::table('access_menus')->insert([
            'id' => (string) Str::ulid(), 'portal_id' => $portal->id,
            'code' => $code, 'name' => 'Reader Cutover Finance', 'path' => $route,
            'sort_order' => 198, 'permission_view' => $permission.'view',
            'permission_create' => $permission.'prepare',
            'permission_update' => $permission.'activate', 'permission_delete' => null,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Access Matrix and Spatie role/user grants remain manual. No GL or reader switch.
    }

    public function down(): void
    {
        throw new RuntimeException('I17 UAT and two-party sign-off are financial evidence; forward-only.');
    }
};
