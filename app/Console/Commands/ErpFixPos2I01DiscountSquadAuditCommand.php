<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\DiscountSquadIdentity;
use App\Services\DiscountSquadIdentityResolver;
use App\Services\DiscountSquadService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class ErpFixPos2I01DiscountSquadAuditCommand extends Command
{
    protected $signature = 'erp:fix-pos-2:i01-audit
        {--nisj= : Optional exact Squad NISJ probe; no identity value in output}
        {--cashier-nisj= : Optional read-only permission parity probe for cashier login NISJ}
        {--json : JSON output}';
    protected $description = 'Read-only audit Discount Squad identity, nullable snapshot FK and quota constraints';

    public function handle(DiscountSquadIdentityResolver $resolver, DiscountSquadService $discount): int
    {
        $checks = [];
        $diagnostics = [];
        $probe = null;
        $cashierProbe = null;
        try {
            $diagnostics = $resolver->diagnostics();
            $checks['identity_master_readable'] = true;
            $checks['users_columns'] = Schema::hasColumns('users', ['id', 'nisj', 'is_active']);
            $checks['usage_columns'] = Schema::hasColumns('discount_squad_usages', [
                'discount_id', 'sale_id', 'outlet_id', 'user_id', 'nisj', 'user_name', 'period_key', 'used_at',
            ]);
            $checks['sale_snapshot_columns'] = Schema::hasColumns('sales', [
                'discount_squad_user_id', 'discount_squad_nisj', 'discount_squad_name', 'discount_squad_period_key',
            ]);
            foreach (['discount_squad_usages' => 'user_id', 'sales' => 'discount_squad_user_id'] as $table => $column) {
                $meta = Schema::hasTable($table)
                    ? collect(Schema::getColumns($table))->firstWhere('name', $column) : null;
                $checks[$table . '_user_nullable'] = (bool) ($meta['nullable'] ?? false);
            }
            $checks['quota_unique'] = Schema::hasTable('discount_squad_usages')
                && collect(Schema::getIndexes('discount_squad_usages'))->contains(function (array $index) {
                    $columns = array_map('strtolower', $index['columns'] ?? []);
                    sort($columns);
                    return ($index['unique'] ?? false) && $columns === ['nisj', 'period_key'];
                });

            $checks['matrix_discount_menu'] = Schema::hasColumns('access_menus', ['permission_view', 'is_active'])
                && DB::table('access_menus')->where('permission_view', 'discount.view')->where('is_active', true)->exists();
            $checks['spatie_discount_permission'] = Schema::hasColumns('permissions', ['name', 'guard_name'])
                && DB::table('permissions')->where('name', 'discount.view')
                    ->where('guard_name', config('auth.defaults.guard', 'web'))->exists();

            if ($this->option('nisj') !== null) {
                $identity = $resolver->find((string) $this->option('nisj'));
                $probe = [
                    'eligible' => $identity !== null,
                    'linked_active_user' => $identity?->userId !== null,
                    'quota_available_today_app_timezone' => $identity !== null
                        ? $discount->isAvailableForNisj($identity->nisj) : null,
                ];
            }

            if ($this->option('cashier-nisj') !== null) {
                $cashierProbe = $this->cashierPermissionProbe((string) $this->option('cashier-nisj'));
            }

            $passed = !in_array(false, $checks, true);
            $status = !$passed ? 'SAFE_STOP_SCHEMA_OR_PERMISSION_CATALOG'
                : (($diagnostics['duplicate_nisj_groups'] ?? 0) > 0 || ($diagnostics['active_without_nisj'] ?? 0) > 0
                    ? 'READ_ONLY_PASS_DATA_REVIEW' : 'READ_ONLY_PASS_HTTP_UAT_PENDING');
            $this->line(json_encode([
                'contract' => 'ERP-FIX-POS-2-V1-I01-DISCOUNT-SQUAD',
                'mode' => 'READ_ONLY', 'status' => $status,
                'checks' => $checks, 'diagnostics' => $diagnostics, 'probe' => $probe,
                'cashier_permission_probe' => $cashierProbe,
                'database_writes' => 0,
                'note' => 'Raw matrix/Spatie probe does not grant rights; actual snapshot scope and HTTP 200/403 require UAT.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return $passed ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $e) {
            // No SQL bind values, credentials, token, name or NISJ are printed.
            $this->line(json_encode([
                'contract' => 'ERP-FIX-POS-2-V1-I01-DISCOUNT-SQUAD',
                'mode' => 'READ_ONLY', 'status' => 'SAFE_STOP_AUDIT_ERROR',
                'checks' => $checks, 'error_type' => get_class($e), 'database_writes' => 0,
            ], JSON_PRETTY_PRINT));
            return self::FAILURE;
        }
    }

    private function cashierPermissionProbe(string $nisj): array
    {
        $users = DB::table('users')->whereRaw('LOWER(TRIM(nisj)) = ?', [DiscountSquadIdentity::key($nisj)])
            ->limit(2)->get(['id', 'is_active']);
        if ($users->count() !== 1) {
            return ['status' => 'USER_NOT_FOUND_OR_AMBIGUOUS'];
        }
        $user = $users->first();
        $required = [
            'user_access_assignments' => ['user_id', 'access_role_id', 'access_level_id'],
            'access_role_menu_permissions' => ['menu_id', 'access_role_id', 'access_level_id', 'can_view'],
            'access_menus' => ['id', 'is_active', 'permission_view'],
            'permissions' => ['id', 'name', 'guard_name'],
            'model_has_permissions' => ['permission_id', 'model_type', 'model_id'],
            'model_has_roles' => ['role_id', 'model_type', 'model_id'],
            'role_has_permissions' => ['role_id', 'permission_id'],
        ];
        foreach ($required as $table => $columns) {
            if (!Schema::hasColumns($table, $columns)) {
                return ['status' => 'PROBE_SCHEMA_UNSUPPORTED'];
            }
        }
        $assignments = DB::table('user_access_assignments')->where('user_id', $user->id)
            ->limit(2)->get(['access_role_id', 'access_level_id']);
        if ($assignments->count() !== 1) {
            return ['status' => 'MATRIX_ASSIGNMENT_NOT_FOUND_OR_AMBIGUOUS'];
        }

        $assignment = $assignments->first();
        $menus = DB::table('access_menus')->where('permission_view', 'discount.view')->where('is_active', true)->pluck('id');
        $matrixView = false;
        foreach ($menus as $menuId) {
            $rows = DB::table('access_role_menu_permissions')->where('access_role_id', $assignment->access_role_id)
                ->where('menu_id', $menuId);
            $exact = $assignment->access_level_id
                ? (clone $rows)->where('access_level_id', $assignment->access_level_id)->limit(2)->get() : collect();
            $effective = $exact->isNotEmpty() ? $exact : (clone $rows)->whereNull('access_level_id')->limit(2)->get();
            if ($effective->count() > 1) {
                return ['status' => 'MATRIX_ROW_AMBIGUOUS'];
            }
            $matrixView = $matrixView || (bool) ($effective->first()->can_view ?? false);
        }

        $permissions = DB::table('permissions')->where('name', 'discount.view')
            ->where('guard_name', config('auth.defaults.guard', 'web'))->pluck('id');
        $type = (new User())->getMorphClass();
        $direct = DB::table('model_has_permissions')->where('model_id', $user->id)
            ->where('model_type', $type)->whereIn('permission_id', $permissions)->exists();
        $roles = DB::table('model_has_roles')->where('model_id', $user->id)
            ->where('model_type', $type)->pluck('role_id');
        $inherited = DB::table('role_has_permissions')->whereIn('role_id', $roles)
            ->whereIn('permission_id', $permissions)->exists();

        return [
            'status' => 'READ_ONLY_RAW_GRANTS',
            'user_active' => $user->is_active === null || (bool) $user->is_active,
            'matrix_candidate_view' => $matrixView,
            'spatie_direct_grant' => $direct,
            'spatie_inherited_grant' => $inherited,
            'raw_parity' => $matrixView === ($direct || $inherited),
            'note' => 'Matrix portal visibility and live HTTP middleware still require UAT; no grant was written.',
        ];
    }
}
