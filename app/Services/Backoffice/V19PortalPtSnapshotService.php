<?php

namespace App\Services\Backoffice;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Compact PT snapshot from Data Squad/outlet and Finance outlet mappings.
 * Only executed for Backoffice authentication, not for portal navigation.
 * This is display state; Sanctum/Spatie/Access Matrix still authorize APIs.
 */
final class V19PortalPtSnapshotService
{
    private const COMPANIES = ['BKJB', 'MDMF', 'APB'];
    private const CHAMBERS = [
        // ERP_V10_I01_V19_OPERATIONAL: no implicit grant from legacy warehouse.
        'operational' => ['Operasional', ['sales', 'pos', 'spv', 'inventory', 'cogs', 'operational']],
        'human-resources' => ['Human Resources', ['human-resource']],
        // V20-I01 changes card placement only. The 'purchasing' portal code,
        // permission grants, order routes and legacy workflow stay unchanged.
        // ERP_V10_I01_V19_FINANCE: independent HPP portal, purchasing stays intact.
        'finance' => ['Finance', ['finance', 'hpp', 'bank', 'purchasing']],
        'general-affair' => ['General Affair', ['general-affair']],
        'purchasing-procurement' => ['FnB Purchasing & Procurement', ['outlet-shopping']],
        'brand' => ['Brand', ['customer', 'brand']],
        'executive' => ['Executive', ['owner-overview']],
    ];
    private const WAREHOUSE_PORTALS = [
        'warehouse-operations', 'warehouse-logistic', 'warehouse-logistics',
        'warehouse-hub', 'warehouse-backoffice',
    ];

    public function __construct(private readonly V17ReportRequestCatalog $reports)
    {
    }

    public function forUser(User $user, array $access): array
    {
        try {
            return $this->make($user, $access);
        } catch (Throwable $error) {
            // An optional navigation cache may not make login fail.
            Log::warning('V19 PT snapshot unavailable', ['type' => get_class($error)]);
            return ['contract' => 'v19-i01', 'ready' => false, 'outlets' => []];
        }
    }

    private function make(User $user, array $access): array
    {
        foreach (['outlets', 'finance_companies', 'finance_outlet_company_mappings'] as $table) {
            if (!Schema::hasTable($table)) {
                return ['contract' => 'v19-i01', 'ready' => false, 'outlets' => []];
            }
        }
        $admin = $user->hasRole('admin')
            || strtoupper((string) data_get($access, 'role.code')) === 'ADMIN';
        $active = DB::table('finance_companies')->where('is_active', true)
            ->whereIn('code', self::COMPANIES)->pluck('code')
            ->map(fn ($code) => strtoupper((string) $code))->all();
        [$references, $source, $role, $chamber] = $this->userReferences($user);
        $assigned = [];
        $outletReferences = [];
        foreach (array_unique($references) as $reference) {
            $value = trim((string) $reference);
            if ($value === '') continue;
            $company = preg_replace('/^PT[\s.]+/', '', strtoupper($value));
            if (in_array($company, $active, true)) $assigned[$company] = true;
            else $outletReferences[] = $value;
        }

        $outletIds = array_fill_keys(self::COMPANIES, []);
        $outlets = [];
        $unresolved = [];
        $hasHrId = Schema::hasColumn('outlets', 'hr_outlet_id');
        $columns = ['o.id', 'o.code', 'o.name', 'm.company_code'];
        if ($hasHrId) $columns[] = 'o.hr_outlet_id';
        $mapping = DB::table('outlets as o')
            ->join('finance_outlet_company_mappings as m', function ($join) {
                $join->on('m.outlet_id', '=', 'o.id')->where('m.is_active', true);
            })->whereIn('m.company_code', $active);
        if (Schema::hasColumn('outlets', 'is_active')) $mapping->where('o.is_active', true);
        if ($admin) {
            $rows = $mapping->get($columns);
            $assigned = array_fill_keys(self::COMPANIES, true);
            foreach ($rows as $row) $this->append($row, $outlets, $outletIds);
        } elseif ($outletReferences) {
            $rows = $mapping->where(function ($q) use ($outletReferences, $hasHrId) {
                $q->whereIn('o.id', $outletReferences)
                    ->orWhereIn('o.code', $outletReferences)
                    ->orWhereIn('o.name', $outletReferences);
                if ($hasHrId) $q->orWhereIn('o.hr_outlet_id', $outletReferences);
            })->get($columns);
            foreach ($outletReferences as $reference) {
                $found = $rows->filter(function ($row) use ($reference) {
                    foreach (['id', 'code', 'name', 'hr_outlet_id'] as $field) {
                        if (strcasecmp(trim((string) ($row->{$field} ?? '')), $reference) === 0) return true;
                    }
                    return false;
                });
                $unique = V17AssignmentScopePolicy::uniqueMappedOutlet($found);
                if (!$unique) {
                    $unresolved[] = ['reason' => 'ambiguous_or_missing_finance_outlet'];
                    continue;
                }
                $assigned[$unique['company_code']] = true;
                $record = $found->first(fn ($row) => (string) $row->id === $unique['outlet_id']);
                if ($record) $this->append($record, $outlets, $outletIds);
            }
        }

        $portals = [];
        foreach ((array) ($access['portals'] ?? []) as $item) {
            if (!empty($item['can_view'])) $portals[$this->portalCode($item['code'] ?? '')] = true;
        }
        foreach ((array) ($access['menus'] ?? []) as $item) {
            if (!empty($item['can_view'])) $portals[$this->portalCode($item['portal_code'] ?? '')] = true;
        }
        $gaI13Menus = [];
        if (isset($portals['ga-report-request'])) {
            foreach ((array) ($access['menus'] ?? []) as $menu) {
                if (($menu['portal_code'] ?? '') === 'ga-report-request' && !empty($menu['can_view'])) {
                    $gaI13Menus[(string) ($menu['code'] ?? '')] = true;
                }
            }
        }
        $chambers = [];
        foreach (self::CHAMBERS as $code => [$name, $entries]) {
            $cards = array_map(fn ($portal) => [
                'code' => $portal, 'can_view' => isset($portals[$portal]),
            ], $entries);
            $gaI13Visible = isset($gaI13Menus['ga-i13-'.$code.'-launcher'])
                && (isset($gaI13Menus['ga-i13-'.$code.'-ticketing'])
                    || isset($gaI13Menus['ga-i13-'.$code.'-cctv']));
            if ($gaI13Visible) $cards[] = ['code' => 'ga-report-request', 'can_view' => true];
            $report = $this->reports->forChamber($access, $code);
            $chambers[] = [
                'code' => $code, 'name' => $name,
                'can_view' => count(array_filter($cards, fn ($item) => $item['can_view'])) > 0 || $report['can_view'],
                'portals' => $cards, 'report_request' => $report,
            ];
        }
        $companies = [];
        foreach (self::COMPANIES as $code) {
            $companies[] = [
                'code' => $code, 'name' => 'PT '.$code,
                'group_code' => $code === 'APB' ? 'warehouse' : 'tkj',
                'assigned' => isset($assigned[$code]),
                'can_select' => isset($assigned[$code]),
                'outlet_ids' => array_values(array_unique($outletIds[$code])),
            ];
        }
        $accessRole = strtoupper((string) data_get($access, 'role.code', ''));
        $defaultChamber = in_array($accessRole, ['SQUAD_DEFAULT', 'CASHIER'], true)
            || in_array(strtoupper((string) $role), ['SQUAD_DEFAULT', 'CASHIER', 'SQUAD', 'KASIR'], true)
            ? 'operational' : null;
        $aliases = [
            'operasional' => 'operational', 'human resource' => 'human-resources',
            'general affair' => 'general-affair', 'purchasing' => 'purchasing-procurement',
        ];
        $namedChamber = strtolower(trim((string) $chamber));
        if (!$defaultChamber && isset($aliases[$namedChamber])) $defaultChamber = $aliases[$namedChamber];

        return [
            'contract' => 'v19-i01', 'ready' => true,
            'user_id' => (string) $user->id, 'generated_at' => now()->toIso8601String(),
            'outlets' => array_values($outlets),
            'navigation' => [
                'contract_version' => 'v17-r01-v19-cache',
                'company_groups' => [
                    ['code' => 'tkj', 'name' => 'TKJ', 'company_codes' => ['BKJB', 'MDMF'],
                        'can_select' => isset($assigned['BKJB']) || isset($assigned['MDMF'])],
                    ['code' => 'warehouse', 'name' => 'Warehouse', 'company_codes' => ['APB'],
                        'can_select' => isset($assigned['APB'])],
                ],
                'companies' => $companies, 'chambers' => $chambers,
                'warehouse_portals' => array_map(fn ($code) => [
                    'code' => $code, 'can_view' => isset($portals[$code]),
                ], self::WAREHOUSE_PORTALS),
                'is_admin' => $admin,
                'squad_role' => $role,
                'default_chamber_code' => $defaultChamber,
                'company_scope' => [
                    'company_codes' => array_keys($assigned),
                    'outlet_ids_by_company' => $outletIds,
                    'source' => $source, 'unresolved' => $unresolved,
                ],
            ],
        ];
    }

    private function append(object $row, array &$outlets, array &$outletIds): void
    {
        $pt = strtoupper((string) $row->company_code);
        if (!in_array($pt, self::COMPANIES, true)) return;
        $id = (string) $row->id;
        $outletIds[$pt][] = $id;
        $outlets[$id] = [
            'id' => $id, 'code' => (string) $row->code,
            'name' => (string) $row->name, 'finance_company_code' => $pt,
        ];
    }

    /** Existing priority: Data Squad > active employee assignments > user outlet. */
    private function userReferences(User $user): array
    {
        $references = []; $source = 'none'; $role = null; $chamber = null;
        $nisj = trim((string) ($user->nisj ?? $user->employee?->nisj ?? ''));
        $table = Schema::hasTable('HR_squads') ? 'HR_squads'
            : (Schema::hasTable('hr_squads') ? 'hr_squads' : null);
        if ($table && Schema::hasColumn($table, 'assignment')) {
            $hasUser = Schema::hasColumn($table, 'user_id');
            $hasNisj = Schema::hasColumn($table, 'nisj');
            if (V17AssignmentScopePolicy::hasSquadIdentity($hasUser, $hasNisj, (string) $user->id, $nisj)) {
                $query = DB::table($table)->where(function ($q) use ($user, $nisj, $hasUser, $hasNisj) {
                    if ($hasUser) $q->where('user_id', (string) $user->id);
                    if ($hasNisj && $nisj !== '') {
                        if ($hasUser) $q->orWhere(fn ($inner) => $inner->whereNull('user_id')->where('nisj', $nisj));
                        else $q->where('nisj', $nisj);
                    }
                });
                if (Schema::hasColumn($table, 'deleted_at')) $query->whereNull('deleted_at');
                if (Schema::hasColumn($table, 'status')) {
                    $query->where(fn ($q) => $q->whereNull('status')
                        ->orWhereNotIn('status', ['inactive', 'INACTIVE']));
                }
                $fields = ['assignment'];
                foreach (['company_code', 'pt_code', 'access_role', 'role_name', 'chamber_name'] as $field) {
                    if (Schema::hasColumn($table, $field)) $fields[] = $field;
                }
                foreach ($query->limit(12)->get($fields) as $row) {
                    foreach (['assignment', 'company_code', 'pt_code'] as $field) {
                        if (trim((string) ($row->{$field} ?? '')) !== '') $references[] = trim((string) $row->{$field});
                    }
                    $role ??= $row->access_role ?? $row->role_name ?? null;
                    $chamber ??= $row->chamber_name ?? null;
                }
                if ($references) $source = 'hr_squads';
            }
        }
        if (!$references && Schema::hasTable('assignments') && Schema::hasTable('employees')) {
            $references = DB::table('assignments as a')->join('employees as e', 'e.id', '=', 'a.employee_id')
                ->where('e.user_id', (string) $user->id)->whereNotNull('a.outlet_id')
                ->where(fn ($q) => $q->whereNull('a.status')
                    ->orWhereNotIn('a.status', ['inactive', 'INACTIVE', 'cancelled', 'CANCELLED']))
                ->where(fn ($q) => $q->whereNull('a.end_date')
                    ->orWhereDate('a.end_date', '>=', now()->toDateString()))
                ->distinct()->pluck('a.outlet_id')->all();
            if ($references) $source = 'assignments';
        }
        if (!$references && trim((string) ($user->outlet_id ?? '')) !== '') {
            $references = [(string) $user->outlet_id]; $source = 'users.outlet_id';
        }
        // Report-only stakeholder/observer accounts may have no HR employee
        // outlet. Their explicit report-outlet mapping is a navigation hint
        // only; it never grants a module or changes report data scope.
        if (!$references && $user->relationLoaded('reportOutletAssignments')) {
            $references = $user->reportOutletAssignments->pluck('outlet_id')
                ->filter()->unique()->values()->all();
            if ($references) $source = 'report_outlet_assignments';
        }
        return [$references, $source, $role, $chamber];
    }

    private function portalCode(mixed $value): string
    {
        $code = strtolower(trim((string) $value));
        return [
            'pos-outlet' => 'sales', 'stock-inventory' => 'inventory',
            'general_affair' => 'general-affair', 'hr' => 'human-resource',
            'warehouse-operations-portal' => 'warehouse-operations',
            'purchasing-procurement' => 'purchasing',
        ][$code] ?? $code;
    }
}
