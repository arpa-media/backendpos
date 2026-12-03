<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as Policy;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2V7I01MatrixIdentityResolver;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog as Catalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * V8-I02: surgical reconciliation of Executive chamber DIRECT Spatie permissions.
 * Matrix + active identity remain authoritative. NO role-wide grants, NO task,
 * document, finance or user assignment mutation. Dry-run by default.
 */
final class ErpV8I02SyncExecutiveSpatieCommand extends Command
{
    protected $signature = 'erp-v8:dana-i02-sync
        {--user= : Exact users.id (ULID); recommend previewing one user first}
        {--all-executives : Inspect all users assigned EXECUTIVE, including inactive/invalid for skip reports}
        {--apply : Explicitly write only the two chamber approval permission pivots per eligible user}
        {--json : Print machine-readable output}';

    protected $description = 'ERP V8 I02: preview/apply per-user Executive chamber Spatie reconciliation from effective Access Matrix';

    public function handle(FundRequestV2V7I01MatrixIdentityResolver $identities): int
    {
        $userId = trim((string) $this->option('user'));
        $all = (bool) $this->option('all-executives');
        $apply = (bool) $this->option('apply');
        $json = (bool) $this->option('json');
        if (($userId === '') === !$all || ($userId !== '' && !preg_match('/^[0-9A-Za-z]{26}$/D', $userId))) {
            $this->error('Pilih TEPAT SATU: --user=ULID atau --all-executives. --apply opsional.');
            return self::INVALID;
        }
        if (config('permission.teams', false)) {
            $this->error('Spatie Teams aktif: scoped team grants belum didukung oleh I02; tidak ada perubahan.');
            return self::FAILURE;
        }
        foreach (['users', 'user_access_assignments', 'access_roles', 'access_levels',
            'access_portals', 'access_menus', 'access_role_portal_permissions',
            'access_role_menu_permissions', 'permissions',
            config('permission.table_names.model_has_permissions', 'model_has_permissions')] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error('Missing required table: ' . $table);
                return self::FAILURE;
            }
        }
        $guard = 'web'; // Matches the V7 I02 catalog and existing POS user permission guard.
        $definitions = Catalog::chamberEntitlements();
        $permissionNames = [];
        foreach ($definitions as $chamber => $def) {
            $permissionNames[$chamber] = [
                'view' => $def['approval_view'], 'process' => $def['approval_process'],
            ];
        }
        $permissionRows = DB::table('permissions')->where('guard_name', $guard)
            ->whereIn('name', array_merge(...array_map('array_values', array_values($permissionNames))))
            ->get(['id', 'name'])->keyBy('name');
        $missingPermissions = [];
        foreach ($permissionNames as $chamber => $names) {
            foreach ($names as $name) {
                if (!$permissionRows->has($name)) $missingPermissions[] = $name;
            }
        }
        if ($missingPermissions !== []) {
            $this->error('Catalog Spatie belum lengkap: ' . implode(', ', $missingPermissions)
                . '. Jalankan php artisan migrate --force terlebih dahulu.');
            return self::FAILURE;
        }

        $query = User::query()->select('users.*');
        if ($all) {
            $query->whereIn('users.id', DB::table('user_access_assignments as a')
                ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
                ->where('r.code', 'EXECUTIVE')->select('a.user_id'));
        } else {
            $query->whereKey($userId);
        }
        $users = $query->orderBy('users.id')->get();
        if ($users->isEmpty()) {
            $this->error('User tidak ditemukan; tidak ada perubahan.');
            return self::FAILURE;
        }
        $result = ['mode' => $apply ? 'APPLY' : 'DRY_RUN', 'users' => [],
            'summary' => ['inspected' => 0, 'eligible' => 0, 'grant' => 0, 'revoke' => 0, 'unchanged' => 0, 'skipped' => 0]];
        $pivot = config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $morph = (new User())->getMorphClass();
        $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
            ->where('is_active', true)->first(['id']);
        if (!$portal) {
            $this->error('Portal PRv2 tidak aktif/absen. Tidak ada perubahan.');
            return self::FAILURE;
        }
        foreach ($users as $user) {
            ++$result['summary']['inspected'];
            $id = (string) $user->getKey();
            $identity = $identities->resolve($user);
            $entry = ['user' => $id, 'role' => $identity['role'], 'level' => $identity['level'],
                'status' => 'OK', 'changes' => [], 'warnings' => []];
            if (!$identity['active'] || strtoupper((string) $identity['role']) !== 'EXECUTIVE') {
                $entry['status'] = 'SKIP_INVALID_OR_NON_EXECUTIVE_IDENTITY';
                ++$result['summary']['skipped'];
                $result['users'][] = $entry;
                continue;
            }
            ++$result['summary']['eligible'];
            $desired = [];
            $permissionIds = [];
            foreach ($definitions as $chamber => $def) {
                $eligible = Policy::isExecutiveLevelForChamber((string) $identity['level'], $chamber);
                $matrix = $eligible ? $this->matrixGrant($portal->id, $identity, $def) : ['view' => false, 'process' => false];
                foreach (['view', 'process'] as $verb) {
                    $name = $permissionNames[$chamber][$verb];
                    $pid = (string) $permissionRows->get($name)->id;
                    $permissionIds[$pid] = $name;
                    $desired[$pid] = $eligible && (bool) $matrix[$verb];
                }
            }
            $current = DB::table($pivot)->where('model_type', $morph)->where('model_id', $id)
                ->whereIn('permission_id', array_keys($permissionIds))->pluck('permission_id')
                ->map(static fn ($v) => (string) $v)->flip();
            $adds = []; $removes = [];
            foreach ($desired as $pid => $allow) {
                $has = $current->has((string) $pid);
                $operation = $allow ? ($has ? 'KEEP' : 'GRANT') : ($has ? 'REVOKE' : 'KEEP');
                if ($operation === 'GRANT') $adds[] = $pid;
                if ($operation === 'REVOKE') $removes[] = $pid;
                if ($operation !== 'KEEP') {
                    $entry['changes'][] = ['permission' => $permissionIds[$pid], 'action' => $operation];
                    ++$result['summary'][strtolower($operation)];
                } else {
                    ++$result['summary']['unchanged'];
                }
            }
            if ($apply && ($adds !== [] || $removes !== [])) {
                try {
                    DB::transaction(static function () use ($pivot, $morph, $id, $adds, $removes): void {
                        if ($removes !== []) {
                            DB::table($pivot)->where('model_type', $morph)->where('model_id', $id)
                                ->whereIn('permission_id', $removes)->delete();
                        }
                        foreach ($adds as $pid) {
                            DB::table($pivot)->insertOrIgnore([
                                'permission_id' => $pid, 'model_type' => $morph, 'model_id' => $id,
                            ]);
                        }
                    }, 3);
                } catch (Throwable $e) {
                    $this->error("Rekonsiliasi gagal untuk {$id}: {$e->getMessage()}");
                    return self::FAILURE;
                }
            }
            if ($adds === [] && $removes === []) $entry['status'] = 'ALREADY_SYNCED';
            $result['users'][] = $entry;
        }
        if ($apply) app(PermissionRegistrar::class)->forgetCachedPermissions();
        if ($json) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info('ERP V8 I02 — '. $result['mode'] . ' / Executive scoped Matrix→Spatie');
            foreach ($result['users'] as $entry) {
                $this->line($entry['user'] . ' ' . $entry['role'] . '/' . $entry['level'] . ' [' . $entry['status'] . ']');
                foreach ($entry['changes'] as $change) $this->line('  ' . $change['action'] . ' ' . $change['permission']);
            }
            $this->line('SUMMARY ' . json_encode($result['summary']));
            $this->warn($apply ? 'Mutasi hanya pada direct Spatie model_has_permissions; tidak ada approval dilakukan.'
                : 'READ-ONLY. Untuk menerapkan: ulangi dengan --apply setelah memeriksa daftar GRANT/REVOKE.');
        }
        return self::SUCCESS;
    }

    /** Duplicate role/level grants fail closed. Exact-level row overrides base. */
    private function effectiveRow(string $table, string $column, string $resource, array $identity, array $fields): ?object
    {
        $rows = DB::table($table)->where('access_role_id', $identity['role_id'])
            ->where($column, $resource)
            ->where(static fn ($q) => $q->whereNull('access_level_id')
                ->orWhere('access_level_id', $identity['level_id']))
            ->get(array_merge(['access_level_id'], $fields));
        $exact = $rows->filter(static fn ($r) => (string) ($r->access_level_id ?? '') === (string) $identity['level_id']);
        if ($exact->count() > 1) return null;
        if ($exact->count() === 1) return $exact->first();
        $base = $rows->filter(static fn ($r) => $r->access_level_id === null);
        return $base->count() === 1 ? $base->first() : null;
    }

    private function matrixGrant(string $portalId, array $identity, array $def): array
    {
        $deny = ['view' => false, 'process' => false];
        $menu = DB::table('access_menus')->where('portal_id', $portalId)
            ->where('code', $def['approval_menu'])->where('is_active', true)
            ->first(['id', 'permission_view', 'permission_update']);
        if (!$menu || (string) $menu->permission_view !== $def['approval_view']
            || (string) $menu->permission_update !== $def['approval_process']) return $deny;
        $portalGrant = $this->effectiveRow('access_role_portal_permissions', 'portal_id',
            (string) $portalId, $identity, ['can_view']);
        if (!$portalGrant || !(bool) $portalGrant->can_view) return $deny;
        $menuGrant = $this->effectiveRow('access_role_menu_permissions', 'menu_id',
            (string) $menu->id, $identity, ['can_view', 'can_edit']);
        if (!$menuGrant) return $deny;
        return ['view' => (bool) $menuGrant->can_view,
            'process' => (bool) $menuGrant->can_view && (bool) $menuGrant->can_edit];
    }
}
