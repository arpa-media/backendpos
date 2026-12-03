<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2V7I05ChamberApprovalGate;
use App\Services\UserManagementService;
use App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Read-only pre/post evidence of per-chamber PRv2 & Reimburse authorization. */
final class ErpPermissionV1I05ApprovalSnapshotCommand extends Command
{
    protected $signature = 'erp-permission:i05-approval-snapshot
        {--nisj= : Exact username or NISJ of ONE user}
        {--out= : Basename to save sanitized JSON in storage/app/private/erp-permission-v1-i05}
        {--compare= : Basename of an earlier snapshot, diff all authorization fields}';

    protected $description = 'I05 read-only PRv2/Reimburse approval and Matrix authorization baseline';

    public function handle(UserManagementService $management, FundRequestV2V7I05ChamberApprovalGate $gate): int
    {
        try {
            $id = trim((string) $this->option('nisj'));
            if ($id === '' || strlen($id) > 64) throw new RuntimeException('--nisj=<exact user identifier> is mandatory.');
            if (! method_exists($management, 'buildSessionAccess')
                || (new \ReflectionMethod($management, 'buildSessionAccess'))->getNumberOfParameters() < 3) {
                throw new RuntimeException('I03 read-only Access Matrix snapshot is required.');
            }
            $users = User::query()->where('username', $id)->orWhere('nisj', $id)->limit(3)->get();
            if ($users->count() !== 1) throw new RuntimeException('Account missing or ambiguous.');
            $user = $users->first();
            $snapshot = $management->buildSessionAccess($user, null, true);
            $role = strtoupper((string) ($snapshot['role']['code'] ?? ''));
            $level = strtoupper((string) ($snapshot['level']['code'] ?? ''));
            $portal = collect($snapshot['portals'] ?? [])->first(static fn ($p): bool =>
                ($p['code'] ?? '') === FundRequestV2V7I02MatrixCatalog::PORTAL_CODE);
            $menus = collect($snapshot['menus'] ?? []);
            $matrix = [];
            foreach (FundRequestV2V7I02MatrixCatalog::chamberEntitlements() as $chamber => $grant) {
                $matching = $menus->filter(static fn ($m): bool =>
                    ($m['code'] ?? '') === $grant['approval_menu']
                    && ($m['permission_view'] ?? '') === $grant['approval_view']
                    && ($m['permission_update'] ?? '') === $grant['approval_process']);
                $menu = $matching->count() === 1 ? $matching->first() : [];
                $matrix[$chamber] = [
                    'menu_unique' => $matching->count() === 1,
                    'can_view' => (bool) ($menu['can_view'] ?? false),
                    'can_process' => (bool) ($menu['can_edit'] ?? false),
                    'approval_view' => (string) $grant['approval_view'],
                    'approval_process' => (string) $grant['approval_process'],
                ];
            }
            $piv = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');
            $rp = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
            $uid = (string) $user->getKey();
            $type = (string) $user->getMorphClass();
            $direct = DB::table($piv)->join('permissions', 'permissions.id', '=', $piv.'.permission_id')
                ->where($piv.'.model_id', $uid)->where($piv.'.model_type', $type)
                ->orderBy('permissions.guard_name')->orderBy('permissions.name')
                ->get(['permissions.name', 'permissions.guard_name'])
                ->map(static fn ($p): array => ['name' => (string) $p->name, 'guard' => (string) $p->guard_name])->all();
            $roles = DB::table($rp)->join('roles', 'roles.id', '=', $rp.'.role_id')
                ->where($rp.'.model_id', $uid)->where($rp.'.model_type', $type)
                ->orderBy('roles.guard_name')->orderBy('roles.name')
                ->get(['roles.name', 'roles.guard_name'])
                ->map(static fn ($r): array => ['name' => (string) $r->name, 'guard' => (string) $r->guard_name])->all();
            $viewPairs = $gate->candidatePairs($user, false)->map(static fn ($p): string =>
                $p->company_code.'|'.$p->chamber_code)->unique()->sort()->values()->all();
            $processPairs = $gate->candidatePairs($user, true)->map(static fn ($p): string =>
                $p->company_code.'|'.$p->chamber_code)->unique()->sort()->values()->all();
            $evidence = [
                'account_id' => $uid,
                'active' => (bool) $user->is_active,
                'access_role' => $role,
                'access_level' => $level,
                'approval_portal_visible' => (bool) ($portal['can_view'] ?? false),
                'roles' => $roles,
                'direct_permission_identities' => $direct,
                'chamber_matrix' => $matrix,
                'candidate_view_company_chambers' => $viewPairs,
                'candidate_process_company_chambers' => $processPairs,
                'admin_self_approval_config' => (bool) config('erp_v11_i02.admin_self_approval_enabled', false),
            ];
            $sha = hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR));
            $report = ['version' => 'ERP-PERMISSION-V1-I05', 'evidence_sha256' => $sha,
                'evidence' => $evidence, 'note' => 'Read-only authorization evidence, not a proof of per-document task/status decisions.'];
            if ($this->option('compare')) {
                $old = json_decode((string) file_get_contents($this->checkedPath((string) $this->option('compare'), true)), true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($old) || ($old['version'] ?? '') !== 'ERP-PERMISSION-V1-I05')
                    throw new RuntimeException('Comparison file is not an I05 approval snapshot.');
                $same = (string) ($old['evidence_sha256'] ?? '') === $sha;
                $report['compare'] = ['reference_sha256' => (string) ($old['evidence_sha256'] ?? ''), 'equal' => $same];
                if (!$same) $this->warn('AUTHORIZATION DRIFT: inspect role/level, chamber Matrix and scoped view/process pairs before proceeding.');
            }
            if ($this->option('out')) {
                $file = $this->checkedPath((string) $this->option('out'), false);
                if (file_exists($file)) throw new RuntimeException('Snapshot exists; refuse overwrite.');
                $directory = dirname($file);
                if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory))
                    throw new RuntimeException('Cannot create private report directory.');
                file_put_contents($file, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n", LOCK_EX);
                @chmod($file, 0600);
                $this->info('Snapshot saved: '.basename($file));
            }
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return ($this->option('compare') && !($report['compare']['equal'] ?? false)) ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('I05 SNAPSHOT SAFE STOP: '.$e->getMessage());
            return self::FAILURE;
        }
    }

    private function checkedPath(string $basename, bool $mustExist): string
    {
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,90}\.json$/D', $basename))
            throw new RuntimeException('Use safe basename ending in .json, no directory traversal.');
        $path = storage_path('app/private/erp-permission-v1-i05/'.$basename);
        if ($mustExist && !is_file($path)) throw new RuntimeException('Snapshot file not found.');
        return $path;
    }
}
