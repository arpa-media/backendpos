<?php

namespace App\Services\Backoffice;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V17 I01: read-only, opt-in corporate/chamber context. No legacy access is promoted.
 * This context is NOT an authorization token; every protected business endpoint
 * must enforce actual company + chamber + module permissions in later iterations.
 */
final class V17NavigationContextService
{
    private const TABLES = [
        'finance_companies', 'v17_business_groups', 'v17_business_group_companies',
        'v17_chambers', 'v17_group_chambers', 'v17_user_company_memberships',
        'v17_user_company_chambers', 'access_roles', 'access_levels',
    ];

    public function forUser(User $user): array
    {
        $user->loadMissing(['roles', 'accessAssignment.role', 'accessAssignment.level']);
        $legacyRole = strtoupper((string) ($user->accessAssignment?->role?->code ?? ''));
        $spatie = $user->roles->pluck('name')->map(fn ($v) => strtoupper((string) $v))->all();
        $isLegacySpecial = in_array($legacyRole, ['STAKEHOLDER', 'OBSERVER', 'CASHIER', 'SQUAD_DEFAULT'], true)
            || count(array_intersect($spatie, ['STAKEHOLDER', 'OBSERVER', 'CASHIER'])) > 0;
        $warehouseLegacy = $legacyRole === 'WAREHOUSE' || in_array('WAREHOUSE', $spatie, true);

        $base = [
            'contract' => 'v17.i01',
            'selection_required' => false,
            'mode' => $isLegacySpecial ? 'legacy_special' : ($warehouseLegacy ? 'legacy_warehouse' : 'legacy'),
            'capabilities' => [
                'corporate_picker' => false,
                'chamber_picker' => false,
                'warehouse_direct' => $warehouseLegacy,
                'company_chamber_enforcement' => false,
            ],
            'allowed_units' => [], 'allowed_companies' => [], 'allowed_chambers' => [],
        ];
        if (! $this->schemaReady() || $isLegacySpecial) {
            return $base;
        }

        $today = now('Asia/Jakarta')->toDateString();
        $memberships = DB::table('v17_user_company_memberships as m')
            ->join('finance_companies as f', 'f.code', '=', 'm.company_code')
            ->join('v17_business_group_companies as bgc', 'bgc.company_code', '=', 'f.code')
            ->join('v17_business_groups as bg', 'bg.code', '=', 'bgc.group_code')
            ->where('m.user_id', $user->id)
            ->where('m.is_active', true)->where('f.is_active', true)->where('bg.is_active', true)
            ->where(function ($q) use ($today): void { $q->whereNull('m.effective_from')->orWhereDate('m.effective_from', '<=', $today); })
            ->where(function ($q) use ($today): void { $q->whereNull('m.effective_to')->orWhereDate('m.effective_to', '>=', $today); })
            ->orderBy('bg.sort_order')->orderBy('f.code')
            ->get(['m.id as membership_id', 'm.company_code', 'f.name as company_name',
                'f.legal_name', 'bg.code as group_code', 'bg.name as group_name',
                'bg.landing_path as group_path', 'bg.sort_order as group_sort']);

        if ($memberships->isEmpty()) {
            return $base;
        }
        $chamberRows = DB::table('v17_user_company_chambers as mc')
            ->join('v17_chambers as ch', 'ch.code', '=', 'mc.chamber_code')
            ->join('v17_user_company_memberships as member', 'member.id', '=', 'mc.membership_id')
            ->join('v17_business_group_companies as unit_company', 'unit_company.company_code', '=', 'member.company_code')
            ->join('v17_group_chambers as gc', function ($join): void {
                $join->on('gc.chamber_code', '=', 'ch.code')
                    ->on('gc.group_code', '=', 'unit_company.group_code');
            })
            ->join('access_roles as ar', 'ar.id', '=', 'mc.access_role_id')
            ->whereIn('mc.membership_id', $memberships->pluck('membership_id')->all())
            ->where('mc.is_active', true)->where('ch.is_active', true)->where('ar.is_active', true)
            ->orderBy('ch.sort_order')
            ->get(['mc.membership_id', 'gc.group_code', 'ch.code as chamber_code', 'ch.name as chamber_name',
                'ch.landing_path', 'ar.code as role_code', 'mc.access_level_id']);

        $levels = DB::table('access_levels')->whereIn('id', $chamberRows->pluck('access_level_id')->filter()->all())
            ->pluck('code', 'id');
        $companies = [];
        $units = [];
        $chambers = [];
        foreach ($memberships as $membership) {
            $groupCode = (string) $membership->group_code;
            // The APB Warehouse uses explicit company membership, no TKJ chamber card.
            if ($groupCode === 'WAREHOUSE') {
                $accessible = true;
            } else {
                $accessible = $chamberRows->contains(fn ($row) =>
                    (string) $row->membership_id === (string) $membership->membership_id
                    && (string) $row->group_code === $groupCode
                    && $this->roleMatchesChamber((string) $row->role_code, (string) $row->chamber_code));
            }
            if (! $accessible) {
                continue;
            }
            $companies[] = [
                'code' => (string) $membership->company_code, 'name' => (string) $membership->company_name,
                'legal_name' => (string) ($membership->legal_name ?? ''), 'unit_code' => $groupCode,
            ];
            if (! isset($units[$groupCode])) {
                $units[$groupCode] = [
                    'code' => $groupCode, 'name' => (string) $membership->group_name,
                    'path' => (string) $membership->group_path, 'company_codes' => [],
                    'requires_chamber' => $groupCode !== 'WAREHOUSE',
                ];
            }
            $units[$groupCode]['company_codes'][] = (string) $membership->company_code;
            if ($groupCode !== 'TKJ') {
                continue;
            }
            foreach ($chamberRows as $row) {
                if ((string) $row->membership_id !== (string) $membership->membership_id || (string) $row->group_code !== $groupCode) {
                    continue;
                }
                if (! $this->roleMatchesChamber((string) $row->role_code, (string) $row->chamber_code)) {
                    continue;
                }
                $key = (string) $row->chamber_code;
                $chambers[$key] ??= [
                    'code' => $key, 'name' => (string) $row->chamber_name,
                    'path' => (string) $row->landing_path, 'company_codes' => [],
                    'access_role_code' => strtoupper((string) $row->role_code),
                    'access_level_code' => $levels->get((string) ($row->access_level_id ?? '')),
                ];
                $chambers[$key]['company_codes'][] = (string) $membership->company_code;
            }
        }
        if ($companies === []) {
            return $base;
        }
        $units = array_values(array_map(function ($unit) {
            $unit['company_codes'] = array_values(array_unique($unit['company_codes']));
            return $unit;
        }, $units));
        $chambers = array_values(array_map(function ($chamber) {
            $chamber['company_codes'] = array_values(array_unique($chamber['company_codes']));
            return $chamber;
        }, $chambers));
        // In I01, capabilities are deliberately not activated for frontend navigation.
        // I04/I05 activate the new flow only after access guards and UI are deployed.
        return array_replace($base, [
            'mode' => $warehouseLegacy ? 'legacy_warehouse' : 'legacy',
            'allowed_units' => $units, 'allowed_companies' => $companies, 'allowed_chambers' => $chambers,
        ]);
    }

    private function schemaReady(): bool
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }
        return true;
    }

    private function roleMatchesChamber(string $roleCode, string $chamberCode): bool
    {
        return strtoupper($roleCode) === strtoupper($chamberCode);
    }
}
