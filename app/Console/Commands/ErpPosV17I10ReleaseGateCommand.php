<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * V17-I10: deploy gate. READ ONLY; never provisions users, permissions or DB rows.
 * A PASS is not a substitute for cross-tenant API/role UAT.
 */
final class ErpPosV17I10ReleaseGateCommand extends Command
{
    protected $signature = 'erp-pos-v17:i10-release-gate {--strict : Fail on warnings as well as errors} {--json : Output only machine-readable JSON} {--report= : Write a JSON report to an explicit file path}';
    protected $description = 'Read-only V17 I01-I09 integration, corporate scope, Executive and rollout readiness checks';

    private array $checks = [];
    private int $errors = 0;
    private int $warnings = 0;

    private const CHAMBERS = [
        'OPERASIONAL', 'HUMAN_RESOURCE', 'FINANCE', 'GENERAL_AFFAIR',
        'PURCHASING', 'BRAND', 'EXECUTIVE',
    ];

    private function record(string $id, string $status, string $description, mixed $details = null): void
    {
        if ($status === 'FAIL') $this->errors++;
        elseif ($status === 'WARN') $this->warnings++;
        $this->checks[] = compact('id', 'status', 'description', 'details');
        if (!$this->option('json')) {
            $this->line(sprintf('[%-4s] %-41s %s%s', $status, $id, $description,
                $details === null ? '' : ' | '.(is_scalar($details) ? $details : json_encode($details))));
        }
    }

    private function hasTables(array $names): bool
    {
        foreach ($names as $table) if (!Schema::hasTable($table)) return false;
        return true;
    }

    private function baseReadiness(): void
    {
        $tables = [
            'finance_companies','outlets','finance_outlet_company_mappings',
            'access_roles','access_levels','access_portals','access_menus',
            'v17_business_groups','v17_business_group_companies','v17_chambers','v17_group_chambers',
            'v17_user_company_memberships','v17_user_company_chambers',
            'v17_company_chamber_assignment_audits','v17_company_ceos',
            'v17_company_chamber_executives','v17_executive_hierarchy_audits',
            'v17_chamber_report_request_items',
        ];
        $missing = array_values(array_filter($tables, fn (string $table) => !Schema::hasTable($table)));
        $this->record('schema.migrations', $missing ? 'FAIL' : 'PASS', 'Required I01-I09 tables', $missing ?: count($tables));
    }

    private function legalEntities(): void
    {
        if (!$this->hasTables(['finance_companies','v17_business_group_companies','v17_group_chambers'])) return;
        foreach (['BKJB'=>'TKJ','MDMF'=>'TKJ','APB'=>'WAREHOUSE'] as $pt => $group) {
            $exists = DB::table('finance_companies')->where('code',$pt)->where('is_active',true)->exists();
            $mapping = DB::table('v17_business_group_companies')->where('company_code',$pt)->value('group_code');
            $status = !$exists || $mapping !== $group ? 'FAIL' : 'PASS';
            $this->record('company.'.$pt, $status, 'Company master/group', ['expected'=>$group,'found'=>$mapping,'active'=>$exists]);
        }
        $apbChamber = DB::table('v17_group_chambers')->where('group_code','WAREHOUSE')->count();
        $this->record('warehouse.separation', $apbChamber ? 'WARN' : 'PASS', 'APB remains outside seven TKJ Chambers', $apbChamber);
        $tkjCodes = DB::table('v17_group_chambers')->where('group_code','TKJ')->pluck('chamber_code')->all();
        $missing = array_values(array_diff(self::CHAMBERS, $tkjCodes));
        $this->record('chamber.catalog', $missing ? 'FAIL' : 'PASS', 'Seven TKJ Chambers registered', $missing ?: count($tkjCodes));
    }

    private function roleLevelCatalog(): void
    {
        if (!$this->hasTables(['access_roles','access_levels','access_portals'])) return;
        $missing = array_values(array_diff(self::CHAMBERS, DB::table('access_roles')
            ->where('is_active',true)->pluck('code')->all()));
        $this->record('matrix.chamber-roles', $missing ? 'FAIL' : 'PASS', 'Chamber access roles active', $missing ?: 7);
        $level = DB::table('access_levels')->where('code','EXECUTIVE')->where('is_active',true)->exists();
        $this->record('matrix.executive-level', $level ? 'PASS' : 'FAIL', 'EXECUTIVE access level active');
        $missingPortals = [];
        foreach (self::CHAMBERS as $chamber) {
            $portal = 'v17-report-'.strtolower(str_replace('_','-',$chamber));
            if (!DB::table('access_portals')->where('code',$portal)->where('is_active',true)->exists()) {
                $missingPortals[] = $portal;
            }
        }
        $this->record('matrix.report-request', $missingPortals ? 'FAIL' : 'PASS', 'Per-Chamber Report & Request portals', $missingPortals ?: 7);
    }

    private function outletOwnership(): void
    {
        if (!$this->hasTables(['outlets','finance_outlet_company_mappings'])) return;
        $today = now('Asia/Makassar')->toDateString();
        $active = fn ($q) => $q->where('is_active',true)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from','<=',$today))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to','>=',$today));
        $mappings = $active(DB::table('finance_outlet_company_mappings'));
        $multi = (clone $mappings)->select('outlet_id')->groupBy('outlet_id')
            ->havingRaw('COUNT(DISTINCT company_code) > 1')->limit(20)->pluck('outlet_id')->all();
        $this->record('scope.duplicate-ownership', $multi ? 'FAIL' : 'PASS', 'No outlet active in multiple PTs today', $multi);
        $unknown = (clone $mappings)->whereNotIn('company_code',['BKJB','MDMF','APB'])->count();
        $this->record('scope.company-mapping', $unknown ? 'WARN' : 'PASS', 'Mapping company codes expected', $unknown);
        $orphan = DB::table('outlets as o')->where('o.is_active',true)
            ->whereNotExists(function ($query) use ($today) {
                $query->selectRaw('1')->from('finance_outlet_company_mappings as m')
                    ->whereColumn('m.outlet_id','o.id')->where('m.is_active',true)
                    ->where(fn($q) => $q->whereNull('m.effective_from')->orWhereDate('m.effective_from','<=',$today))
                    ->where(fn($q) => $q->whereNull('m.effective_to')->orWhereDate('m.effective_to','>=',$today));
            })->count();
        $this->record('scope.unmapped-outlets', $orphan ? 'WARN' : 'PASS', 'Active outlets without current mapping', $orphan);
    }

    private function assignmentIntegrity(): void
    {
        if (!$this->hasTables(['v17_user_company_memberships','v17_user_company_chambers','access_roles','access_levels'])) return;
        $mismatch = DB::table('v17_user_company_chambers as c')
            ->join('v17_user_company_memberships as m','m.id','=','c.membership_id')
            ->leftJoin('access_roles as r','r.id','=','c.access_role_id')
            ->leftJoin('access_levels as l','l.id','=','c.access_level_id')
            ->where('c.is_active',true)->where('m.is_active',true)
            ->where(fn ($q) => $q->whereNull('r.code')->orWhereColumn('r.code','<>','c.chamber_code')
                ->orWhereNull('l.code')->orWhere('r.is_active',false)->orWhere('l.is_active',false))
            ->count();
        $this->record('assignment.role-level', $mismatch ? 'FAIL' : 'PASS', 'Active Chamber assignments use matching active role and level', $mismatch);
        $apbChambers = DB::table('v17_user_company_chambers as c')
            ->join('v17_user_company_memberships as m','m.id','=','c.membership_id')
            ->where('m.company_code','APB')->where('c.is_active',true)->count();
        $this->record('assignment.apb-chamber', $apbChambers ? 'WARN' : 'PASS', 'APB has no TKJ Chamber assignment', $apbChambers);
    }

    private function executiveStaffing(): void
    {
        if (!$this->hasTables(['v17_company_ceos','v17_company_chamber_executives','v17_user_company_memberships','v17_user_company_chambers','access_levels'])) return;
        $today = now('Asia/Makassar')->toDateString();
        foreach (['BKJB','MDMF'] as $pt) {
            $ceo = DB::table('v17_company_ceos')->where('company_code',$pt)->where('is_active',true)->first();
            $ceoEligible = $ceo?->user_id ? DB::table('v17_user_company_memberships as m')
                ->join('v17_user_company_chambers as c','c.membership_id','=','m.id')
                ->join('access_roles as r','r.id','=','c.access_role_id')
                ->join('access_levels as l','l.id','=','c.access_level_id')
                ->where('m.user_id',$ceo->user_id)->where('m.company_code',$pt)->where('m.is_active',true)
                ->where('c.chamber_code','EXECUTIVE')->where('c.is_active',true)
                ->where('r.code','EXECUTIVE')->where('l.code','EXECUTIVE')
                ->where(fn($q) => $q->whereNull('m.effective_from')->orWhereDate('m.effective_from','<=',$today))
                ->where(fn($q) => $q->whereNull('m.effective_to')->orWhereDate('m.effective_to','>=',$today))
                ->exists() : false;
            $this->record('ceo.'.$pt, $ceoEligible ? 'PASS' : 'WARN', 'Active CEO has valid EXECUTIVE assignment', $ceo?->user_id);
            foreach (self::CHAMBERS as $chamber) {
                $slot = DB::table('v17_company_chamber_executives')->where('company_code',$pt)
                    ->where('chamber_code',$chamber)->where('is_active',true)->first();
                $eligible = $slot?->user_id ? DB::table('v17_user_company_memberships as m')
                    ->join('v17_user_company_chambers as c','c.membership_id','=','m.id')
                    ->join('access_levels as l','l.id','=','c.access_level_id')
                    ->where('m.user_id',$slot->user_id)->where('m.company_code',$pt)->where('m.is_active',true)
                    ->where('c.chamber_code',$chamber)->where('c.is_active',true)->where('l.code','EXECUTIVE')
                    ->where(fn($q) => $q->whereNull('m.effective_from')->orWhereDate('m.effective_from','<=',$today))
                    ->where(fn($q) => $q->whereNull('m.effective_to')->orWhereDate('m.effective_to','>=',$today))
                    ->exists() : false;
                $status = $eligible ? 'PASS' : 'WARN';
                $this->record('executive.'.$pt.'.'.$chamber, $status,
                    $slot ? 'Executive Chamber currently eligible' : 'Executive Chamber slot missing/inactive',
                    $slot?->user_id);
            }
        }
    }

    private function routeContract(): void
    {
        $expected = [
            'v17.backoffice.navigation-context',
            'v17.backoffice.navigation-session.show',
            'v17.backoffice.navigation-session.validate',
            'v17.backoffice.chamber-report-request.index',
            'v17.backoffice.chamber-report-request.open',
            'v17.backoffice.tkj.scope-options',
        ];
        foreach ($expected as $name) {
            $route = Route::getRoutes()->getByName($name);
            if (!$route) {
                $this->record('route.'.$name, 'FAIL', 'Route is missing');
                continue;
            }
            $middleware = $route->gatherMiddleware();
            $hasAuth = in_array('auth:sanctum', $middleware, true);
            $this->record('route.'.$name, $hasAuth ? 'PASS' : 'FAIL',
                'Route registered with Sanctum', ['path'=>$route->uri(),'auth'=>$hasAuth]);
        }
        $bootstrap = base_path('bootstrap/app.php');
        $guard = is_file($bootstrap) && str_contains((string) file_get_contents($bootstrap),
            'V17TkjScopedReports::class');
        $this->record('route.scope-middleware', $guard ? 'PASS' : 'FAIL', 'I08 report scope middleware registered');
    }

    public function handle(): int
    {
        try {
            $this->baseReadiness();
            $this->legalEntities();
            $this->roleLevelCatalog();
            $this->outletOwnership();
            $this->assignmentIntegrity();
            $this->executiveStaffing();
            $this->routeContract();
        } catch (Throwable $e) {
            $this->record('runtime.exception','FAIL','Audit query/runtime failed', get_class($e).': '.$e->getMessage());
        }
        // Explicit release limitation: these APIs are not shown to be tenant-isolated by I08.
        $this->record('coverage.erp-other-modules','WARN',
            'HR / GA / Purchasing / Stock / HPP / GL / exports / mutation APIs need independent PT-scope review');
        $this->record('coverage.android-live-uat','WARN',
            'Offline sync / cashier report / online rounding require staging device UAT; not exercised by this command');
        $this->record('coverage.legacy-exceptions','WARN',
            'Unenrolled users and Stakeholder/Observer retain legacy access; audit existing policies separately');
        $result = [
            'contract'=>'v17.i10.release-gate',
            'checked_at'=>now('Asia/Makassar')->toIso8601String(),
            'read_only'=>true,'errors'=>$this->errors,'warnings'=>$this->warnings,
            'status'=>$this->errors ? 'FAIL' : ($this->warnings ? 'CONDITIONAL' : 'PASS'),
            'strict' => (bool) $this->option('strict'),
            'checks'=>$this->checks,
        ];
        $report = (string)$this->option('report');
        if ($report !== '') {
            $encoded = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false || @file_put_contents($report, $encoded) === false) {
                $this->record('report.output','FAIL','Unable to save report to requested path',$report);
            }
        }
        if ($this->option('json')) $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        else $this->info(sprintf('I10 RELEASE GATE: %s | errors=%d | warnings=%d | strict=%s',
            $this->errors ? 'FAIL' : ($this->warnings ? 'CONDITIONAL' : 'PASS'),
            $this->errors,$this->warnings,$this->option('strict') ? 'on':'off'));
        return ($this->errors || ($this->warnings && $this->option('strict'))) ? self::FAILURE : self::SUCCESS;
    }
}
