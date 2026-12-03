<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * ERP V10 I17 — Cash & Bank navigation ownership.
 * IMPORTANT: no new grants, role pivots, finance journal or transaction mutations.
 * Legacy Finance paths and permissions are preserved exactly as before.
 */
return new class extends Migration {
    private const LINKS = [
        // code, bank route, original Finance Access Matrix path, display, order.
        ['bank-i17-book-transfer', '/bank/book-transfer', '/finance/book-transfer', 'Book Transfer', 20],
        ['bank-i17-cash-in', '/bank/cash-in', '/finance/cash-in', 'Cash In', 30],
        ['bank-i17-cash-out', '/bank/cash-out', '/finance/cash-out', 'Cash Out', 40],
        ['bank-i17-bank-in', '/bank/bank-in', '/finance/bank-in', 'Bank In', 50],
        ['bank-i17-bank-out', '/bank/bank-out', '/finance/bank-out', 'Bank Out', 60],
        ['bank-i17-expense-report', '/bank/expense-report', '/finance/expense-report', 'Expense Report', 70],
        ['bank-i17-settlement', '/bank/settlement', '/finance/settlement', 'Bank Settlement', 80],
    ];

    public function up(): void
    {
        foreach (['access_portals', 'access_menus', 'access_role_menu_permissions', 'access_role_portal_permissions'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException("ERP V10 I17: missing Access Matrix table {$table}. No changes applied.");
            }
        }

        DB::transaction(function (): void {
            $finance = DB::table('access_portals')->where('code', 'finance')->lockForUpdate()->first();
            $bank = DB::table('access_portals')->where('code', 'bank')->lockForUpdate()->first();
            if (!$finance || !$bank || !$finance->is_active || !$bank->is_active) {
                throw new RuntimeException('ERP V10 I17: active finance and bank portals required.');
            }
            if (!in_array((string) $bank->name, ['Bank Settlement', 'Cash & Bank'], true)) {
                throw new RuntimeException('ERP V10 I17: bank portal renamed by another customization; audit before applying.');
            }

            // Preflight every row before writing anything. Source permissions must
            // come from the *canonical Finance menu* (never invent a grant).
            $rows = [];
            foreach (self::LINKS as [$code, $path, $legacyPath, $name, $sort]) {
                $source = DB::table('access_menus')
                    ->where('portal_id', $finance->id)
                    ->where('path', $legacyPath)
                    ->orderByRaw('CASE WHEN permission_view IS NULL THEN 1 ELSE 0 END')
                    ->first();
                if (!$source || !$source->is_active) {
                    throw new RuntimeException("ERP V10 I17: missing active Finance menu {$legacyPath}; no bank alias created.");
                }
                $collision = DB::table('access_menus')->where('portal_id', $bank->id)->where('path', $path)->first();
                if ($collision && (string) $collision->code !== $code) {
                    throw new RuntimeException("ERP V10 I17: bank path {$path} belongs to a different menu.");
                }
                $existing = DB::table('access_menus')->where('code', $code)->first();
                if ($existing && ((string) $existing->portal_id !== (string) $bank->id
                        || (string) $existing->path !== $path
                        || (string) $existing->permission_view !== (string) $source->permission_view
                        || (string) $existing->permission_create !== (string) $source->permission_create
                        || (string) $existing->permission_update !== (string) $source->permission_update
                        || (string) $existing->permission_delete !== (string) $source->permission_delete)) {
                    throw new RuntimeException("ERP V10 I17: conflicting existing menu {$code}.");
                }
                $rows[] = compact('code', 'path', 'name', 'sort', 'source', 'existing');
            }

            $now = now();
            DB::table('access_portals')->where('id', $bank->id)->update([
                'name' => 'Cash & Bank',
                'description' => 'Treasury, kas dan bank, serta Bank Settlement.',
                'updated_at' => $now,
            ]);

            foreach ($rows as $row) {
                if ($row['existing']) continue; // Preserve any grants/configuration on reapply.
                $source = $row['source'];
                DB::table('access_menus')->insert([
                    'id' => (string) Str::ulid(),
                    'portal_id' => $bank->id,
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'path' => $row['path'],
                    'sort_order' => $row['sort'],
                    'permission_view' => $source->permission_view,
                    'permission_create' => $source->permission_create,
                    'permission_update' => $source->permission_update,
                    'permission_delete' => $source->permission_delete,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            // Deliberately DO NOT write role/menu/portal permission pivots.
            // User Management > Access Matrix is the authority for grants.
        }, 3);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Intentionally no-op: Access Matrix grants made by admins after I17
        // are production data; migration rollback must not delete them.
        // The guarded code installer has a separate --rollback operation.
    }
};
