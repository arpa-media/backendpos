<?php

namespace App\Services\Backoffice;

use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2V4I01Hf01Scope;
use App\Services\UserManagementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class V17NavigationContextResolver
{
    public const CONTRACT_VERSION = 'v17-r01';

    private const COMPANY_CODES = ['BKJB', 'MDMF', 'APB'];

    /**
     * The portal codes refer to the EXISTING Access Matrix catalog.
     * No role, squad, or chamber label is allowed to grant a portal.
     * "warehouse" in TKJ/operational means the existing HPP/COGS portal.
     */
    private const CHAMBERS = [
        ['code' => 'operational', 'name' => 'Operasional',
            // ERP_V10_I01_V17_OPERATIONAL: warehouse stays legacy, not a card grant.
            'portals' => ['sales', 'pos', 'spv', 'inventory', 'cogs', 'operational']],
        ['code' => 'human-resources', 'name' => 'Human Resources',
            'portals' => ['human-resource']],
        ['code' => 'finance', 'name' => 'Finance',
            // ERP_V10_I01_V17_FINANCE: HPP independent of Finance portal.
            'portals' => ['finance', 'hpp', 'bank']],
        ['code' => 'general-affair', 'name' => 'General Affair',
            'portals' => ['general-affair']],
        ['code' => 'purchasing-procurement', 'name' => 'Purchasing & Procurement',
            'portals' => ['purchasing']],
        ['code' => 'brand', 'name' => 'Brand',
            'portals' => ['customer', 'brand']],
        ['code' => 'executive', 'name' => 'Executive',
            'portals' => ['owner-overview']],
    ];

    private const WAREHOUSE_PORTAL_CODES = [
        'warehouse-operations', 'warehouse-logistic', 'warehouse-logistics',
        'warehouse-hub', 'warehouse-backoffice',
    ];

    public function __construct(private readonly UserManagementService $users,
        private readonly V17ReportRequestCatalog $reportRequests)
    {
    }

    /**
     * Read-only company lookup. The existing UserManagementService may
     * initialize a *missing* Access Matrix assignment, as /auth/me already does.
     * We never create PT assignments, rewrite Squad, or modify permissions.
     */
    public function resolve(User $user): array
    {
        $access = $this->users->currentSessionSnapshot($user)['access'] ?? [];
        $isAdmin = $user->hasRole('admin')
            || strtoupper((string) data_get($access, 'role.code')) === 'ADMIN';

        $assignment = $this->resolveAssignmentCompanies($user);
        $assigned = $assignment['company_codes'];
        $outletsByCompany = $assignment['outlet_ids_by_company'];
        if ($isAdmin) {
            // Admin may select every PT and its active Finance-mapped outlets.
            // This does not bypass module-level Access Matrix permissions.
            $outletsByCompany = $this->adminOutletsByCompany();
        }

        $companies = [];
        foreach (self::COMPANY_CODES as $code) {
            $companies[] = [
                'code' => $code,
                'name' => 'PT ' . $code,
                'group_code' => $code === 'APB' ? 'warehouse' : 'tkj',
                'assigned' => in_array($code, $assigned, true),
                'can_select' => $isAdmin || in_array($code, $assigned, true),
                'outlet_ids' => $outletsByCompany[$code] ?? [],
            ];
        }

        $groups = [
            [
                'code' => 'tkj',
                'name' => 'TKJ',
                'company_codes' => ['BKJB', 'MDMF'],
                'can_select' => $isAdmin || count(array_intersect($assigned, ['BKJB', 'MDMF'])) > 0,
            ],
            [
                'code' => 'warehouse',
                'name' => 'Warehouse',
                'company_codes' => ['APB'],
                'can_select' => $isAdmin || in_array('APB', $assigned, true),
            ],
        ];

        $allowedPortals = [];
        foreach ((array) ($access['portals'] ?? []) as $portal) {
            if (!empty($portal['can_view'])) {
                $code = $this->normalizePortal($portal['code'] ?? '');
                if ($code !== '') {
                    $allowedPortals[$code] = true;
                }
            }
        }
        // Menus are another evidence of Access Matrix grants. They must
        // already have can_view=true in the effective session snapshot.
        foreach ((array) ($access['menus'] ?? []) as $menu) {
            if (!empty($menu['can_view'])) {
                $code = $this->normalizePortal($menu['portal_code'] ?? '');
                if ($code !== '') {
                    $allowedPortals[$code] = true;
                }
            }
        }

        // Purchasing V2 has one portal but distinct chamber-specific menus.
        // Check BOTH portal and relevant menu; otherwise enabling one chamber
        // would accidentally display all seven chambers.
        $v2Visible = collect((array) ($access['portals'] ?? []))->contains(
            static fn (array $portal): bool => (string) ($portal['code'] ?? '') === 'pur-v2-fund-requests'
                && ($portal['can_view'] ?? false) === true
        );
        $v2Menus = [];
        if ($v2Visible) {
            foreach ((array) ($access['menus'] ?? []) as $menu) {
                if (!empty($menu['can_view'])
                    && ($menu['portal_code'] ?? null) === 'pur-v2-fund-requests') {
                    $v2Menus[(string) ($menu['code'] ?? '')] = true;
                }
            }
        }
        // ERP V6 I03: Executive approval menu is SHARED in User Management,
        // but each chamber card must follow the active Access Matrix LEVEL.
        // A global menu grant does not light up unrelated chambers. This is a
        // navigation hint; document decisions still use I01/I02 server policy.
        $v2ByChamber = [
            'operational' => ['pur-v2-request-operasional'],
            'human-resources' => ['pur-v2-request-human-resource'],
            'finance' => ['pur-v2-request-finance', 'pur-v2-approval-finance-reviewer',
                'pur-v2-approval-finance-approver'],
            'general-affair' => ['pur-v2-request-general-affair', 'pur-v2-approval-ga'],
            'purchasing-procurement' => ['pur-v2-request-purchasing'],
            'brand' => ['pur-v2-request-brand'],
            'executive' => ['pur-v2-request-executive', 'pur-v2-approval-admin-override', 'pur-v2-approval-finance-approver'], // ERP-PD-FIX-V1-I20
        ];
        $v2ExecutiveOrigins = [
            'operational' => 'OPERASIONAL', 'human-resources' => 'HUMAN_RESOURCE',
            'finance' => 'FINANCE', 'general-affair' => 'GENERAL_AFFAIR',
            'purchasing-procurement' => 'PURCHASING', 'brand' => 'BRAND',
            'executive' => 'EXECUTIVE',
        ];
        $v2Role = (string) data_get($access, 'role.code', '');
        $v2Level = (string) data_get($access, 'level.code', '');
        // ERP V8 I03: Chamber entry must follow the SAME live V7 I05 pairs as
        // Executive approval queue. Old V6 global approval menu is not a grant.
        // Only privileged roles are candidates; the gate independently checks
        // exact role+level, PT, Matrix, Spatie, and explicit DENY.
        $v8I03ReviewOrigins = [];
        if (in_array(strtoupper(trim($v2Role)), ['EXECUTIVE', 'ADMIN'], true)) {
            $pairs = app(\App\Services\PurchasingV2\FundRequestV2V7I05ChamberApprovalGate::class)
                ->candidatePairs($user, false);
            foreach ($pairs as $pair) {
                $v8I03ReviewOrigins[(string) $pair->chamber_code] = true;
            }
        }

        $gaI13Menus = [];
        if (isset($allowedPortals['ga-report-request'])) {
            foreach ((array) ($access['menus'] ?? []) as $menu) {
                if (($menu['portal_code'] ?? '') === 'ga-report-request' && !empty($menu['can_view'])) {
                    $gaI13Menus[(string) ($menu['code'] ?? '')] = true;
                }
            }
        }
        $chambers = [];
        foreach (self::CHAMBERS as $definition) {
            $portals = [];
            foreach ($definition['portals'] as $portalCode) {
                $portals[] = [
                    'code' => $portalCode,
                    'can_view' => isset($allowedPortals[$portalCode]),
                ];
            }

            $report = $this->reportRequests->forChamber($access, $definition['code']);
            // V8 I03: retire V6 global approval menu as a navigation gate.
            // A live V7 I05 authorized pair is required for every approval entry.
            $v8I03Origin = $v2ExecutiveOrigins[$definition['code']] ?? '';
            $canViewV2 = isset($v8I03ReviewOrigins[$v8I03Origin])
                || ($definition['code'] === 'executive' && $v8I03ReviewOrigins !== []);
            foreach ($v2ByChamber[$definition['code']] ?? [] as $menuCode) {
                if (isset($v2Menus[$menuCode])
                    // I20: the Finance Approver menu may open Executive only for
                    // the canonical actor; this is still a UI hint, not a grant.
                    && ($definition['code'] !== 'executive'
                        || $menuCode !== 'pur-v2-approval-finance-approver'
                        || \App\Domain\PurchasingV2\FundRequestV2I20FinanceApproverContract::actor($v2Role, $v2Level))) {
                    $canViewV2 = true;
                    break;
                }
            }
            if ($canViewV2) {
                $portals[] = ['code' => 'pur-v2-fund-requests', 'can_view' => true];
            }
            $gaChamber = (string) $definition['code'];
            $gaI13Visible = isset($gaI13Menus['ga-i13-'.$gaChamber.'-launcher'])
                && (isset($gaI13Menus['ga-i13-'.$gaChamber.'-ticketing'])
                    || isset($gaI13Menus['ga-i13-'.$gaChamber.'-cctv']));
            if ($gaI13Visible) {
                $portals[] = ['code' => 'ga-report-request', 'can_view' => true];
            }

            $chambers[] = [
                'code' => $definition['code'],
                'name' => $definition['name'],
                'can_view' => $canViewV2 || count(array_filter($portals, fn ($p) => $p['can_view'])) > 0 || $report['can_view'],
                'portals' => $portals,
                'report_request' => $report,
            ];
        }

        $warehousePortals = [];
        foreach (self::WAREHOUSE_PORTAL_CODES as $portalCode) {
            $warehousePortals[] = [
                'code' => $portalCode,
                'can_view' => isset($allowedPortals[$portalCode]),
            ];
        }
        // NOTE: Old 'warehouse' = HPP/COGS, not APB Warehouse Operations.
        // Avoid treating it as a Warehouse-APB permission or granting it.

        return [
            'contract_version' => self::CONTRACT_VERSION,
            'company_groups' => $groups,
            'companies' => $companies,
            'chambers' => $chambers,
            'warehouse_portals' => $warehousePortals,
            'is_admin' => $isAdmin,
            'squad_role' => $assignment['squad_role'],
            'default_chamber_code' => $this->defaultChamberCode($access, $assignment),
            'company_scope' => [
                'company_codes' => $isAdmin ? self::COMPANY_CODES : $assigned,
                'outlet_ids_by_company' => $outletsByCompany,
                'source' => $assignment['source'],
                'unresolved' => $assignment['unresolved'],
            ],
        ];
    }

    /**
     * Purchasing V2 read path: only the current, server-authorized PT/outlet
     * scope. Avoid computing the complete menu, portal and report snapshot on
     * every list row or launcher refresh. No persistent cache is used.
     *
     * This preserves the same ADMIN detection and assignment precedence as
     * resolve(); this method does NOT grant an Access Matrix permission.
     *
     * @return array{company_codes:list<string>,outlet_ids_by_company:array<string,array>,source:string,unresolved:array}
     */
    public function resolveCompanyScope(User $user): array
    {
        $assigned = $this->resolveAssignmentCompanies($user);
        $roleCode = DB::table('user_access_assignments as ua')
            ->join('access_roles as ar', 'ar.id', '=', 'ua.access_role_id')
            ->where('ua.user_id', (string) $user->getKey())
            ->value('ar.code');
        $isAdmin = $user->hasRole('admin') || strtoupper((string) $roleCode) === 'ADMIN';

        return [
            'company_codes' => $isAdmin ? self::COMPANY_CODES : $assigned['company_codes'],
            'outlet_ids_by_company' => $isAdmin
                ? $this->adminOutletsByCompany() : $assigned['outlet_ids_by_company'],
            'source' => $assigned['source'],
            'unresolved' => $assigned['unresolved'],
        ];
    }

    /**
     * ERP V6 I01: authoritative ASSIGNED PT scope, without the administrative
     * Spatie-role expansion in resolveCompanyScope().
     *
     * Executive PRv2 approval uses Access Matrix role/level (not Spatie's old
     * admin label). A stale Spatie admin role must NOT grant all companies.
     * The source is the same Squad -> employee assignment -> outlet mapping
     * precedence as the PT selector. No V17 chamber/executive nomination.
     *
     * @return array{company_codes:list<string>,outlet_ids_by_company:array<string,array>,source:string,unresolved:array}
     */
    public function resolveAssignedCompanyScope(User $user): array
    {
        $assigned = $this->resolveAssignmentCompanies($user);
        return [
            'company_codes' => $assigned['company_codes'],
            'outlet_ids_by_company' => $assigned['outlet_ids_by_company'],
            'source' => $assigned['source'],
            'unresolved' => $assigned['unresolved'],
        ];
    }

    private function adminOutletsByCompany(): array
    {
        $outlets = ['BKJB' => [], 'MDMF' => [], 'APB' => []];
        if (! Schema::hasTable('finance_outlet_company_mappings') || ! Schema::hasTable('outlets')) {
            return $outlets;
        }

        $rows = DB::table('finance_outlet_company_mappings as m')
            ->join('outlets as o', 'o.id', '=', 'm.outlet_id')
            ->where('m.is_active', true)
            ->whereIn('m.company_code', self::COMPANY_CODES);
        if (Schema::hasColumn('outlets', 'is_active')) {
            $rows->where('o.is_active', true);
        }
        foreach ($rows->get(['o.id', 'm.company_code']) as $row) {
            $code = strtoupper((string) $row->company_code);
            if (isset($outlets[$code])) {
                $outlets[$code][] = (string) $row->id;
            }
        }
        return $outlets;
    }

    private function normalizePortal(mixed $code): string
    {
        $normalized = strtolower(trim((string) $code));
        $aliases = [
            'pos-outlet' => 'sales',
            'stock-inventory' => 'inventory',
            'general_affair' => 'general-affair',
            'hr' => 'human-resource',
            'warehouse-operations-portal' => 'warehouse-operations',
            'purchasing-procurement' => 'purchasing',
        ];

        return $aliases[$normalized] ?? $normalized;
    }

    private function defaultChamberCode(array $access, array $assignment): ?string
    {
        $role = strtoupper(trim((string) data_get($access, 'role.code', '')));
        $squadRole = strtoupper(trim((string) ($assignment['squad_role'] ?? '')));
        if (in_array($role, ['SQUAD_DEFAULT', 'CASHIER'], true)
            || in_array($squadRole, ['SQUAD_DEFAULT', 'CASHIER', 'SQUAD', 'KASIR'], true)) {
            return 'operational';
        }

        $raw = strtolower(trim((string) ($assignment['squad_chamber'] ?? '')));
        $aliases = [
            'operasional' => 'operational',
            'operational' => 'operational',
            'human resource' => 'human-resources',
            'human resources' => 'human-resources',
            'hr' => 'human-resources',
            'finance' => 'finance',
            'general affair' => 'general-affair',
            'purchasing' => 'purchasing-procurement',
            'purchasing & procurement' => 'purchasing-procurement',
            'brand' => 'brand',
            'executive' => 'executive',
        ];

        return $aliases[$raw] ?? null;
    }

    /**
     * Priority: Data Squad assignment > active Employee Assignments > user.outlet_id.
     * Do not union stale fallback sources when a higher-priority link exists.
     * No role-based PT inference: CASHIER/WAREHOUSE alone never grants a PT.
     */
    private function resolveAssignmentCompanies(User $user): array
    {
        $role = null;
        $chamber = null;
        $references = [];
        $source = 'none';
        $nisj = trim((string) ($user->nisj ?? $user->employee?->nisj ?? ''));
        $squadTable = Schema::hasTable('HR_squads') ? 'HR_squads'
            : (Schema::hasTable('hr_squads') ? 'hr_squads' : null);

        // Never execute an unscoped Squad lookup. Some legacy Squad schemas
        // have neither user_id nor a linked NISJ for a particular user.
        $hasSquadUserId = $squadTable && Schema::hasColumn($squadTable, 'user_id');
        $hasSquadNisj = $squadTable && Schema::hasColumn($squadTable, 'nisj');
        if ($squadTable && Schema::hasColumn($squadTable, 'assignment')
            && V17AssignmentScopePolicy::hasSquadIdentity(
                (bool) $hasSquadUserId, (bool) $hasSquadNisj, (string) $user->id, $nisj
            )) {
            $squadQuery = DB::table($squadTable)->where(function ($q) use ($user, $nisj, $hasSquadUserId, $hasSquadNisj) {
                if ($hasSquadUserId) {
                    $q->where('user_id', (string) $user->id);
                }
                if ($nisj !== '' && $hasSquadNisj) {
                    if ($hasSquadUserId) {
                        $q->orWhere(function ($pivot) use ($nisj) {
                            $pivot->whereNull('user_id')->where('nisj', $nisj);
                        });
                    } else {
                        $q->where('nisj', $nisj);
                    }
                }
            });
            if (Schema::hasColumn($squadTable, 'deleted_at')) {
                $squadQuery->whereNull('deleted_at');
            }
            if (Schema::hasColumn($squadTable, 'status')) {
                $squadQuery->where(function ($q) {
                    $q->whereNull('status')->orWhereNotIn('status', ['inactive', 'INACTIVE']);
                });
            }

            $fields = ['assignment'];
            foreach (['role_name', 'access_role', 'chamber_name', 'company_code', 'pt_code'] as $column) {
                if (Schema::hasColumn($squadTable, $column)) {
                    $fields[] = $column;
                }
            }
            $squads = $squadQuery->limit(12)->get($fields);
            foreach ($squads as $squad) {
                foreach (['assignment', 'company_code', 'pt_code'] as $field) {
                    $value = trim((string) ($squad->{$field} ?? ''));
                    if ($value !== '') {
                        $references[] = $value;
                    }
                }
                $role ??= trim((string) ($squad->access_role ?? $squad->role_name ?? '')) ?: null;
                $chamber ??= trim((string) ($squad->chamber_name ?? '')) ?: null;
            }
            if ($references !== []) {
                $source = 'hr_squads';
            }
        }

        if ($references === [] && Schema::hasTable('assignments') && Schema::hasTable('employees')) {
            $query = DB::table('assignments as a')
                ->join('employees as e', 'e.id', '=', 'a.employee_id')
                ->where('e.user_id', (string) $user->id)
                ->whereNotNull('a.outlet_id');
            $query->where(function ($q) {
                $q->whereNull('a.status')
                    ->orWhereNotIn('a.status', ['inactive', 'INACTIVE', 'cancelled', 'CANCELLED']);
            });
            $query->where(function ($q) {
                $q->whereNull('a.end_date')->orWhereDate('a.end_date', '>=', now()->toDateString());
            });
            $references = $query->distinct()->pluck('a.outlet_id')->filter()->all();
            if ($references !== []) {
                $source = 'assignments';
            }
        }

        if ($references === [] && trim((string) ($user->outlet_id ?? '')) !== '') {
            $references = [(string) $user->outlet_id];
            $source = 'users.outlet_id';
        }

        $directCodes = [];
        $outletReferences = [];
        foreach (array_unique($references) as $reference) {
            $value = strtoupper(trim((string) $reference));
            $value = preg_replace('/^PT[\s.]+/', '', $value);
            if (in_array($value, self::COMPANY_CODES, true)) {
                $directCodes[] = $value;
            } else {
                $outletReferences[] = (string) $reference;
            }
        }

        $companyOutlets = ['BKJB' => [], 'MDMF' => [], 'APB' => []];
        $codes = $directCodes;
        $unresolved = [];
        if ($outletReferences !== [] && Schema::hasTable('outlets')
            && Schema::hasTable('finance_outlet_company_mappings')) {
            $outletColumns = ['o.id', 'o.code', 'o.name'];
            if (Schema::hasColumn('outlets', 'hr_outlet_id')) {
                $outletColumns[] = 'o.hr_outlet_id';
            }
            $outletColumns[] = 'm.company_code';
            $outletQuery = DB::table('outlets as o')
                ->leftJoin('finance_outlet_company_mappings as m', function ($join) {
                    $join->on('m.outlet_id', '=', 'o.id')->where('m.is_active', true);
                })
                ->where(function ($q) use ($outletReferences) {
                    $q->whereIn('o.id', $outletReferences)
                        ->orWhereIn('o.code', $outletReferences)
                        ->orWhereIn('o.name', $outletReferences);
                    if (Schema::hasColumn('outlets', 'hr_outlet_id')) {
                        $q->orWhereIn('o.hr_outlet_id', $outletReferences);
                    }
                });
            if (Schema::hasColumn('outlets', 'is_active')) {
                $outletQuery->where('o.is_active', true);
            }
            $matches = $outletQuery->get($outletColumns);

            // Resolve EACH reference unambiguously. Same code/name in
            // multiple outlets across PTs must not widen the user's scope.
            foreach ($outletReferences as $reference) {
                $matched = $matches->filter(function ($row) use ($reference) {
                    foreach (['id', 'code', 'name', 'hr_outlet_id'] as $column) {
                        if (strcasecmp(trim((string) ($row->{$column} ?? '')), trim($reference)) === 0) {
                            return true;
                        }
                    }
                    return false;
                });
                $unique = V17AssignmentScopePolicy::uniqueMappedOutlet($matched);
                if ($unique === null) {
                    $unresolved[] = ['reference' => $reference, 'reason' => 'outlet_or_company_mapping_ambiguous'];
                    continue;
                }
                $codes[] = $unique['company_code'];
                $companyOutlets[$unique['company_code']][] = $unique['outlet_id'];
            }
        } elseif ($outletReferences !== []) {
            foreach ($outletReferences as $reference) {
                $unresolved[] = ['reference' => $reference, 'reason' => 'mapping_tables_missing'];
            }
        }

        // Do not accept references to deactivated Finance companies.
        if (Schema::hasTable('finance_companies')) {
            $activeCodes = DB::table('finance_companies')
                ->whereIn('code', self::COMPANY_CODES)
                ->where('is_active', true)
                ->pluck('code')->map(fn ($c) => strtoupper((string) $c))->all();
            $codes = array_values(array_intersect($codes, $activeCodes));
            foreach (self::COMPANY_CODES as $code) {
                if (!in_array($code, $activeCodes, true)) {
                    $companyOutlets[$code] = [];
                }
            }
        } else {
            // The authoritative Finance company catalog is mandatory.
            $codes = [];
            $companyOutlets = ['BKJB' => [], 'MDMF' => [], 'APB' => []];
            $unresolved[] = ['reference' => 'finance_companies', 'reason' => 'mapping_tables_missing'];
        }

        foreach ($companyOutlets as &$outletIds) {
            $outletIds = array_values(array_unique($outletIds));
        }
        unset($outletIds);

        return [
            'company_codes' => array_values(array_unique($codes)),
            'outlet_ids_by_company' => $companyOutlets,
            'squad_role' => $role,
            'squad_chamber' => $chamber,
            'source' => $source,
            'unresolved' => $unresolved,
        ];
    }
}
