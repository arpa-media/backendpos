<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2V7I05ChamberApprovalGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * I08 read-only integration preflight. NO mutations, permission syncing,
 * posting, approval decisions or cutover activation. No token contents exposed.
 * A clean result is only a DB preflight, never a production release approval.
 */
final class ErpAfV1I08IntegrationGateCommand extends Command
{
    protected $signature = 'erp-af:i08-integration-gate
        {--nisj=10012501000 : NISJ target admin}
        {--out= : Unique JSON filename in protected local storage}
        {--json : Print machine-readable report}';

    protected $description = 'I08 READ-ONLY integration gate: ADMIN/DEFAULT, HR/UM Matrix and Spatie, payment pivot, company COA and bridge readiness';

    private const EXPECTED_COUNTS = ['BKJB' => 523, 'MDMF' => 475, 'APB' => 415];
    private const WORKBOOK_SHA = '9825476fde1c4821ef78f8daa90a0e6798eeb51e7b978e68041080f2b0d4fd04';
    private array $checks = [];

    public function handle(FundRequestV2V7I05ChamberApprovalGate $approval): int
    {
        $nisj = trim((string) $this->option('nisj'));
        if (preg_match('/^[0-9A-Za-z_-]{1,64}$/D', $nisj) !== 1) {
            $this->error('Invalid NISJ parameter.');
            return self::FAILURE;
        }
        $out = trim((string) $this->option('out'));
        if ($out !== '' && (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}\.json$/D', $out) || str_contains($out, '..'))) {
            $this->error('--out must be a safe, unique .json basename.');
            return self::FAILURE;
        }
        try {
            $this->schemaChecks();
            $this->actorChecks($nisj, $approval);
            $this->financeChecks();
        } catch (Throwable $e) {
            $this->add('unhandled_read_error', 'BLOCKER', ['error_class' => get_class($e)]);
        }
        $blockers = count(array_filter($this->checks, static fn (array $r): bool => $r['status'] === 'BLOCKER'));
        $warnings = count(array_filter($this->checks, static fn (array $r): bool => $r['status'] === 'WARNING'));
        $report = [
            'program' => 'ERP-AF-V1-I08',
            'generated_at' => now()->toIso8601String(),
            'read_only_database' => true,
            'status' => $blockers ? 'BLOCKED' : ($warnings ? 'NEEDS_REVIEW' : 'CHECKS_PASS'),
            'summary' => ['blockers' => $blockers, 'warnings' => $warnings],
            'actor_nisj' => $nisj,
            'checks' => $this->checks,
            'production_release' => 'NOT_AUTHORIZED_BY_THIS_COMMAND',
            'limitations' => [
                'Sanctum HTTP bearer token, real route 200/403 and approval POST behavior are not tested by CLI.',
                'This command does not verify journal debit/credit totals. Run I07 and V11 I23 separately.',
                'CoA count and workbook SHA do not replace signed accounting import approval, UAT and V11 I24 cutover.',
                'Performance and Capacitor APK checks require separate evidence.',
            ],
        ];
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        if ($out !== '') {
            $dir = storage_path('app/private/erp-af-v1-i08');
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                $this->error('Cannot create private evidence directory.');
                return self::FAILURE;
            }
            $dest = $dir.DIRECTORY_SEPARATOR.$out;
            $handle = @fopen($dest, 'x');
            if ($handle === false) {
                $this->error('Evidence filename already exists or cannot be created.');
                return self::FAILURE;
            }
            try {
                if (!flock($handle, LOCK_EX) || fwrite($handle, $json) !== strlen($json)) {
                    throw new \RuntimeException('Evidence write failed.');
                }
            } catch (Throwable $error) {
                fclose($handle);
                @unlink($dest);
                $this->error('Evidence write failed.');
                return self::FAILURE;
            }
            fclose($handle);
            @chmod($dest, 0600);
        }
        if ((bool) $this->option('json')) {
            $this->line($json);
        } else {
            foreach ($this->checks as $row) {
                $this->line(str_pad($row['status'], 12).' '.$row['code'].' '.json_encode($row['facts'], JSON_UNESCAPED_SLASHES));
            }
            $this->line('I08_STATUS='.$report['status'].' blockers='.$blockers.' warnings='.$warnings);
            if ($out !== '') $this->info('Private evidence: '.$out);
        }
        return $blockers ? self::FAILURE : self::SUCCESS;
    }

    private function add(string $code, string $status, array $facts = []): void
    {
        $this->checks[] = compact('code', 'status', 'facts');
    }

    private function hasTables(array $tables): bool
    {
        foreach ($tables as $table) if (!Schema::hasTable($table)) return false;
        return true;
    }

    private function schemaChecks(): void
    {
        $required = [
            'users', 'user_access_assignments', 'access_roles', 'access_levels',
            'access_portals', 'access_menus', 'access_role_portal_permissions',
            'access_role_menu_permissions', 'payment_methods', 'outlet_payment_method',
            'finance_v11_company_coas', 'finance_v11_coa_mappings',
            'finance_v11_i10_coa_gl_bridges', 'finance_general_postings',
            'finance_journal_entries', 'finance_journal_entry_lines',
        ];
        foreach (['permissions', 'roles', 'model_has_permissions', 'model_has_roles', 'role_has_permissions'] as $key) {
            $name = (string) config('permission.table_names.'.$key, $key);
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) {
                $this->add('spatie_table_configuration_'.$key, 'BLOCKER');
                continue;
            }
            $required[] = $name;
        }
        $missing = array_values(array_filter($required, static fn (string $name): bool => !Schema::hasTable($name)));
        $this->add('required_tables', $missing ? 'BLOCKER' : 'PASS', ['missing' => $missing]);
        if (!$this->hasTables(['payment_methods', 'outlet_payment_method'])) return;
        $columnChecks = [
            ['payment_methods', 'id'], ['payment_methods', 'is_active'],
            ['outlet_payment_method', 'outlet_id'], ['outlet_payment_method', 'payment_method_id'],
            ['outlet_payment_method', 'is_active'],
        ];
        $missingColumns = [];
        foreach ($columnChecks as [$table, $col]) if (!Schema::hasColumn($table, $col)) $missingColumns[] = $table.'.'.$col;
        $this->add('global_payment_pivot_schema', $missingColumns ? 'BLOCKER' : 'PASS', ['missing_columns' => $missingColumns,
            'legacy_payment_outlet_column_present' => Schema::hasColumn('payment_methods', 'outlet_id')]);
    }

    private function actorChecks(string $nisj, FundRequestV2V7I05ChamberApprovalGate $approval): void
    {
        $requires = ['users', 'user_access_assignments', 'access_roles', 'access_levels', 'access_portals',
            'access_menus', 'access_role_portal_permissions', 'access_role_menu_permissions'];
        if (!$this->hasTables($requires)) { $this->add('admin_scope', 'BLOCKER', ['reason'=>'MISSING_MATRIX_SCHEMA']); return; }
        $users = User::query()->where('nisj', $nisj)->limit(2)->get();
        if ($users->count() !== 1 || !(bool) $users->first()->is_active) {
            $this->add('admin_actor', 'BLOCKER', ['reason'=>'MISSING_AMBIGUOUS_OR_INACTIVE']);
            return;
        }
        $user = $users->first();
        $assignments = DB::table('user_access_assignments as a')
            ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
            ->join('access_levels as l', 'l.id', '=', 'a.access_level_id')
            ->where('a.user_id', (string) $user->getKey())->limit(2)
            ->get(['a.access_role_id', 'a.access_level_id', 'r.code as role_code',
                'r.is_active as role_active', 'l.code as level_code', 'l.is_active as level_active']);
        $a = $assignments->count() === 1 ? $assignments->first() : null;
        $valid = $a !== null && strtoupper((string)$a->role_code) === 'ADMIN'
            && strtoupper((string)$a->level_code) === 'DEFAULT' && (bool)$a->role_active && (bool)$a->level_active;
        $this->add('admin_active_assignment', $valid ? 'PASS' : 'BLOCKER',
            ['assignment_count' => $assignments->count(), 'is_admin_default' => $valid]);
        if (!$valid) return;
        $portals = DB::table('access_portals')->where('code', 'human-resource')->where('is_active', 1)->limit(2)->get(['id']);
        if ($portals->count() !== 1) { $this->add('hr_portal', 'BLOCKER', ['reason'=>'UNIQUE_ACTIVE_HR_PORTAL_MISSING']); return; }
        $pid = (string)$portals->first()->id;
        $matrix = [
            ['access_role_portal_permissions','portal_id', $pid, ['can_view']],
        ];
        foreach (['hr-dashboard' => '/portal/human-resource/dashboard', 'hr-user-management' => '/user-management'] as $code => $path) {
            $menu = DB::table('access_menus')->where('portal_id',$pid)->where('code',$code)
                ->where('path',$path)->where('is_active',1)->limit(2)->get(['id']);
            if ($menu->count() !== 1) {
                $this->add('matrix_menu_'.$code, 'BLOCKER', ['reason'=>'UNIQUE_ACTIVE_MENU_MISSING']);
                continue;
            }
            $matrix[] = ['access_role_menu_permissions','menu_id',(string)$menu->first()->id,
                $code === 'hr-user-management' ? ['can_view','can_edit'] : ['can_view']];
        }
        foreach ($matrix as [$table,$fk,$id,$flags]) {
            $rows = DB::table($table)->where('access_role_id', $a->access_role_id)
                ->where('access_level_id', $a->access_level_id)->where($fk, $id)->limit(2)->get();
            $row = $rows->count() === 1 ? $rows->first() : null;
            $ok = $row !== null;
            foreach ($flags as $flag) $ok = $ok && (bool)($row->$flag ?? false);
            $this->add('matrix_'.$fk.'_'.($table === 'access_role_portal_permissions' ? 'portal' : $id),
                $ok ? 'PASS' : 'BLOCKER', ['exact_level_policy_present' => $row !== null, 'required_flags' => $flags]);
        }
        $names = ['auth.me', 'user_management.view', 'user_management.edit'];
        $p = $this->spatie('permissions'); $mp = $this->spatie('model_has_permissions');
        $mr = $this->spatie('model_has_roles'); $rp = $this->spatie('role_has_permissions');
        if (!$this->hasTables([$p,$mp,$mr,$rp])) {
            $this->add('spatie_admin_permissions', 'BLOCKER', ['reason'=>'MISSING_SPATIE_SCHEMA']);
        } else {
            $direct = DB::table($mp.' as m')->join($p.' as p','p.id','=','m.permission_id')
                ->where('m.model_type',$user->getMorphClass())->where('m.model_id',(string)$user->getKey())
                ->where('p.guard_name','web')->whereIn('p.name',$names)->pluck('p.name')->all();
            $inherited = DB::table($mr.' as m')->join($rp.' as rp','rp.role_id','=','m.role_id')
                ->join($p.' as p','p.id','=','rp.permission_id')
                ->where('m.model_type',$user->getMorphClass())->where('m.model_id',(string)$user->getKey())
                ->where('p.guard_name','web')->whereIn('p.name',$names)->pluck('p.name')->all();
            $missing = array_values(array_diff($names, array_unique(array_merge($direct,$inherited))));
            $this->add('spatie_admin_permissions', $missing ? 'BLOCKER' : 'PASS', ['missing_web_grants'=>$missing]);
        }
        try {
            $pairs = $approval->candidatePairs($user, true);
            $pt = $pairs->map(static fn (object $row): string => (string)$row->company_code.'/'.(string)$row->chamber_code)->all();
            $this->add('fund_approval_process_candidates', $pt ? 'PASS' : 'WARNING',
                ['pair_count'=>count($pt), 'company_chamber_pairs'=>$pt,
                    'note'=>'Candidate only. Exact document+task authorization requires HTTP/UAT.']);
        } catch (Throwable $e) {
            $this->add('fund_approval_gate', 'BLOCKER', ['error_class'=>get_class($e)]);
        }
    }

    private function spatie(string $key): string
    {
        $table = (string) config('permission.table_names.'.$key, $key);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table)) throw new \RuntimeException('Unsafe Spatie config');
        return $table;
    }

    private function financeChecks(): void
    {
        if (!$this->hasTables(['finance_v11_company_coas','finance_v11_coa_mappings','finance_v11_i10_coa_gl_bridges'])) {
            $this->add('finance_canonical_preflight','BLOCKER',['reason'=>'MISSING_FINANCE_SCHEMA']); return;
        }
        foreach (self::EXPECTED_COUNTS as $pt => $expected) {
            $stats = DB::table('finance_v11_company_coas')->where('company_code',$pt)
                ->selectRaw('COUNT(*) AS total, COUNT(DISTINCT workbook_sha256) AS versions')->first();
            $actual = (int)($stats->total ?? 0);
            $mismatch = DB::table('finance_v11_company_coas')->where('company_code',$pt)
                ->where(static function ($query): void {
                    $query->whereNull('workbook_sha256')->orWhere('workbook_sha256','<>',self::WORKBOOK_SHA);
                })->exists();
            $this->add('coa_'.$pt, $actual === $expected && !$mismatch && (int)($stats->versions ?? 0) === 1 ? 'PASS' : 'BLOCKER',
                ['actual_count'=>$actual,'expected_count'=>$expected,'workbook_sha_match'=>$actual > 0 && !$mismatch]);
            $mapped = DB::table('finance_v11_coa_mappings')->where('company_code',$pt)->where('is_active',1)->count();
            $bridges = DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$pt)->where('is_active',1)->count();
            $this->add('finance_mapping_bridge_'.$pt, $mapped > 0 && $bridges > 0 ? 'PASS' : 'BLOCKER',
                ['active_mapping_count'=>$mapped, 'active_bridge_count'=>$bridges,
                    'note'=>'Counts are not validity proof. Run I07 and I23 strict.']);
        }
    }
}
