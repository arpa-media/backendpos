<?php

namespace App\Services\Backoffice;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * I04 opt-in Backoffice navigation context. Does not authorize any legacy ERP
 * operation, does not persist a server-side "selected PT" as an authority,
 * and never affects POS tokens, login payloads, or existing routes.
 */
final class V17NavigationSessionService
{
    private const TKJ_COMPANIES = ['BKJB', 'MDMF'];
    private const WAREHOUSE_COMPANIES = ['APB'];
    private const CHAMBERS = [
        'OPERASIONAL', 'HUMAN_RESOURCE', 'FINANCE', 'GENERAL_AFFAIR',
        'PURCHASING', 'BRAND', 'EXECUTIVE',
    ];

    public function __construct(private readonly V17NavigationContextService $legacyContext) {}

    public function context(User $user): array
    {
        $this->assertNotPosToken($user);
        // The I01 context already filters active memberships and chamber roles.
        $original = $this->legacyContext->forUser($user);
        $legacySpecial = ($original['mode'] ?? '') === 'legacy_special' || $this->isSpecialActor($user);
        $companies = [];
        $units = [];
        $chambers = [];

        if (! $legacySpecial && $this->schemaReady() && $user->is_active) {
            foreach (($original['allowed_companies'] ?? []) as $company) {
                $code = strtoupper((string) ($company['code'] ?? ''));
                $unit = strtoupper((string) ($company['unit_code'] ?? ''));
                if ($unit === 'TKJ' && in_array($code, self::TKJ_COMPANIES, true)
                    && $this->companyHasValidChamber($user, $code, $original['allowed_chambers'] ?? [])) {
                    $companies[] = $company;
                } elseif ($unit === 'WAREHOUSE' && in_array($code, self::WAREHOUSE_COMPANIES, true)
                    && $this->hasWarehouseAuthority($user) && $this->activeMembership($user, $code)) {
                    $companies[] = $company;
                }
            }
            $companyCodes = array_column($companies, 'code');
            foreach (($original['allowed_units'] ?? []) as $unit) {
                $unitCode = strtoupper((string) ($unit['code'] ?? ''));
                $filteredCodes = array_values(array_intersect($unit['company_codes'] ?? [], $companyCodes));
                if ($filteredCodes === [] || ! in_array($unitCode, ['TKJ', 'WAREHOUSE'], true)) {
                    continue;
                }
                $unit['company_codes'] = $filteredCodes;
                $units[] = $unit;
            }
            foreach (($original['allowed_chambers'] ?? []) as $chamber) {
                $code = strtoupper((string) ($chamber['code'] ?? ''));
                $filteredCodes = array_values(array_intersect(
                    $chamber['company_codes'] ?? [], self::TKJ_COMPANIES
                ));
                $filteredCodes = array_values(array_intersect($filteredCodes, $companyCodes));
                if ($filteredCodes === [] || ! in_array($code, self::CHAMBERS, true)) {
                    continue;
                }
                $filteredCodes = array_values(array_filter($filteredCodes, fn ($pt) =>
                    $this->activeChamberAssignment($user, $pt, $code)));
                if ($filteredCodes === []) continue;
                $chamber['company_codes'] = $filteredCodes;
                $chambers[] = $chamber;
            }
        }

        $mode = $legacySpecial ? 'legacy_special' : (($original['mode'] ?? '') === 'legacy_warehouse' ? 'legacy_warehouse' : 'legacy');
        $ready = $units !== [];
        $revision = hash('sha256', json_encode([$user->getKey(), $companies, $units, $chambers], JSON_THROW_ON_ERROR));

        return [
            'contract' => 'v17.i04',
            'mode' => $mode,
            'selection_required' => false, // I05 enables chooser; old entry points work.
            'navigation_ready' => $ready,
            'capabilities' => [
                'corporate_picker_ready' => $ready && ! $legacySpecial,
                'selection_validation' => $ready && ! $legacySpecial,
                'legacy_routing_preserved' => true,
                'selected_context_enforced_globally' => false, // I08 is mandatory for all data endpoints.
            ],
            'allowed_units' => $units,
            'allowed_companies' => $companies,
            'allowed_chambers' => $chambers,
            'revision' => $revision,
            'cache_max_age_seconds' => 30,
        ];
    }

    public function validateSelection(User $user, array $input): array
    {
        // Semantic validation: bad shapes -> 422, unauthorized assignment -> 403.
        $unit = strtoupper(trim((string) ($input['unit_code'] ?? '')));
        $company = strtoupper(trim((string) ($input['company_code'] ?? '')));
        $chamber = strtoupper(trim((string) ($input['chamber_code'] ?? '')));
        if (! in_array($unit, ['TKJ', 'WAREHOUSE'], true)
            || ! in_array($company, [...self::TKJ_COMPANIES, ...self::WAREHOUSE_COMPANIES], true)
            || ($unit === 'TKJ' && ! in_array($chamber, self::CHAMBERS, true))
            || ($unit === 'WAREHOUSE' && $chamber !== '')) {
            throw ValidationException::withMessages([
                'selection' => ['Kombinasi unit, PT, dan Chamber tidak dikenal.'],
            ]);
        }
        if (($unit === 'TKJ' && ! in_array($company, self::TKJ_COMPANIES, true))
            || ($unit === 'WAREHOUSE' && ! in_array($company, self::WAREHOUSE_COMPANIES, true))) {
            throw new AuthorizationException('PT tidak berada dalam unit bisnis yang dipilih.');
        }

        // Always resolves fresh from DB; never trusts a browser-provided role or revision.
        $context = $this->context($user);
        if (! $context['navigation_ready'] || $context['mode'] === 'legacy_special') {
            throw new AuthorizationException('Akses navigasi V17 belum diberikan untuk pengguna ini.');
        }
        $hasUnit = collect($context['allowed_units'])->contains(fn ($row) =>
            $row['code'] === $unit && in_array($company, $row['company_codes'], true));
        $hasCompany = collect($context['allowed_companies'])->contains(fn ($row) =>
            $row['code'] === $company && $row['unit_code'] === $unit);
        $hasChamber = $unit === 'WAREHOUSE' || collect($context['allowed_chambers'])->contains(fn ($row) =>
            $row['code'] === $chamber && in_array($company, $row['company_codes'], true));
        if (! $hasUnit || ! $hasCompany || ! $hasChamber) {
            throw new AuthorizationException('Assignment PT/Chamber tidak aktif atau tidak tersedia.');
        }
        return [
            'valid' => true,
            'selection' => [
                'unit_code' => $unit,
                'company_code' => $company,
                'chamber_code' => $unit === 'TKJ' ? $chamber : null,
            ],
            'revision' => $context['revision'],
            'authorizes_erp_modules' => false,
        ];
    }

    private function assertNotPosToken(User $user): void
    {
        $name = strtolower((string) ($user->currentAccessToken()?->name ?? ''));
        // Old POS tokens remain usable for POS; they cannot enter the new
        // Backoffice navigation contract even if a user has multiple roles.
        if ($name === 'pos' || str_starts_with($name, 'pos:')) {
            throw new AuthorizationException('Token sesi POS tidak dapat membuka navigation-session Backoffice.');
        }
    }

    private function activeMembership(User $user, string $company): bool
    {
        $day = now('Asia/Makassar')->toDateString();
        return DB::table('v17_user_company_memberships')
            ->where('user_id', $user->getKey())->where('company_code', $company)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $day))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $day))
            ->exists();
    }

    private function activeChamberAssignment(User $user, string $company, string $chamber): bool
    {
        $day = now('Asia/Makassar')->toDateString();
        return DB::table('v17_user_company_memberships as m')
            ->join('v17_user_company_chambers as c', 'c.membership_id', '=', 'm.id')
            ->join('access_roles as r', 'r.id', '=', 'c.access_role_id')
            ->join('access_levels as l', 'l.id', '=', 'c.access_level_id')
            ->where('m.user_id', $user->getKey())->where('m.company_code', $company)
            ->where('m.is_active', true)->where('c.is_active', true)
            ->where('r.is_active', true)->where('l.is_active', true)
            ->where('c.chamber_code', $chamber)->where('r.code', $chamber)
            ->where(fn ($q) => $q->whereNull('m.effective_from')->orWhereDate('m.effective_from', '<=', $day))
            ->where(fn ($q) => $q->whereNull('m.effective_to')->orWhereDate('m.effective_to', '>=', $day))
            ->exists();
    }

    private function companyHasValidChamber(User $user, string $company, array $chambers): bool
    {
        foreach ($chambers as $row) {
            $code = strtoupper((string) ($row['code'] ?? ''));
            if (in_array($code, self::CHAMBERS, true)
                && in_array($company, $row['company_codes'] ?? [], true)
                && $this->activeChamberAssignment($user, $company, $code)) {
                return true;
            }
        }
        return false;
    }

    private function isSpecialActor(User $user): bool
    {
        $user->loadMissing(['roles', 'accessAssignment.role']);
        $role = strtoupper((string) ($user->accessAssignment?->role?->code ?? ''));
        $spatie = $user->roles->pluck('name')->map(fn ($name) => strtoupper((string) $name))->all();
        $special = ['STAKEHOLDER', 'OBSERVER', 'CASHIER', 'SQUAD_DEFAULT'];
        return in_array($role, $special, true) || count(array_intersect($spatie, $special)) > 0;
    }

    private function hasWarehouseAuthority(User $user): bool
    {
        $user->loadMissing(['roles', 'accessAssignment.role']);
        $role = strtoupper((string) ($user->accessAssignment?->role?->code ?? ''));
        if ($role === 'WAREHOUSE' || $user->hasRole('warehouse')) {
            return true;
        }
        // Explicit APB membership is necessary but is not sufficient alone.
        foreach (['warehouse.dashboard.view', 'warehouse.context'] as $permission) {
            if ($user->can($permission)) return true;
        }
        return false;
    }

    private function schemaReady(): bool
    {
        foreach (['v17_user_company_memberships','v17_user_company_chambers',
            'v17_business_groups','v17_business_group_companies','v17_chambers'] as $table) {
            if (! Schema::hasTable($table)) return false;
        }
        return true;
    }
}
