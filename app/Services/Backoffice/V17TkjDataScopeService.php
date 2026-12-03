<?php

namespace App\Services\Backoffice;

use App\Models\User;
use App\Support\Auth\UserAuthContextResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Per-request V17 scope. The DB mapping (not frontend filters or historical
 * GROUP_CODE lists) is the authoritative source of ownership.
 */
final class V17TkjDataScopeService
{
    public function __construct(
        private readonly V17NavigationSessionService $navigation,
        private readonly UserAuthContextResolver $authScope,
    ) {}

    public function hasTkjMembership(User $user): bool
    {
        if (!Schema::hasTable('v17_user_company_memberships')) return false;
        return DB::table('v17_user_company_memberships')->where('user_id', $user->getKey())
            ->whereIn('company_code', ['BKJB', 'MDMF'])->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', now('Asia/Makassar')->toDateString()))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', now('Asia/Makassar')->toDateString()))
            ->exists();
    }

    public function resolve(User $user, string $company, string $chamber): array
    {
        $company = strtoupper(trim($company));
        $chamber = strtoupper(trim($chamber));
        $this->navigation->validateSelection($user, [
            'unit_code' => 'TKJ', 'company_code' => $company, 'chamber_code' => $chamber,
        ]);
        foreach (['outlets', 'finance_companies', 'finance_outlet_company_mappings'] as $table) {
            if (!Schema::hasTable($table)) throw new AuthorizationException('Master PT/outlet belum siap.');
        }
        if (!DB::table('finance_companies')->where('code', $company)->where('is_active', true)->exists()) {
            throw new AuthorizationException('PT tidak aktif.');
        }
        $today = now('Asia/Makassar')->toDateString();
        $query = DB::table('outlets as o')
            ->join('finance_outlet_company_mappings as m', 'm.outlet_id', '=', 'o.id')
            ->where('m.company_code', $company)->where('m.is_active', true)
            ->where('o.is_active', true)
            ->where(fn ($q) => $q->whereNull('m.effective_from')->orWhereDate('m.effective_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('m.effective_to')->orWhereDate('m.effective_to', '>=', $today));
        if (Schema::hasColumn('outlets', 'type')) $query->where('o.type', 'outlet');
        // Intersect with the actual HR/outlet legacy lock (not just the user's
        // access role or user.outlet_id; an employee may be assigned elsewhere).
        $legacyScope = $this->authScope->resolve($user);
        if (($legacyScope['scope_locked'] ?? false) === true) {
            $lockedId = trim((string) ($legacyScope['resolved_outlet_id'] ?? ''));
            if ($lockedId === '') throw new AuthorizationException('Outlet assignment terkunci tetapi tidak diketahui.');
            $query->where('o.id', $lockedId);
        }
        $outlets = $query->orderBy('o.name')->get(['o.id', 'o.code', 'o.name', 'o.timezone'])
            ->unique('id')->values()->map(fn ($o) => [
                'id' => (string) $o->id, 'code' => (string) ($o->code ?? ''),
                'name' => (string) ($o->name ?? ''), 'timezone' => (string) ($o->timezone ?? 'Asia/Makassar'),
            ])->all();
        return [
            'contract' => 'v17.i08', 'unit_code' => 'TKJ', 'company_code' => $company,
            'chamber_code' => $chamber, 'outlets' => $outlets,
            'outlet_ids' => array_column($outlets, 'id'),
            'all_label' => 'Semua outlet PT '.$company,
            'cache_max_age_seconds' => 0,
        ];
    }

    public function assertOutletInScope(array $scope, string $outletId): void
    {
        if (!in_array($outletId, $scope['outlet_ids'], true)) {
            throw new AuthorizationException('Outlet tidak berada dalam scope PT/Chamber.');
        }
    }

    public function assertMatchingRequestedFilters(array $scope, mixed $rawFilter, mixed $outletId, mixed $outletIds): void
    {
        $company = $scope['company_code'];
        if (is_array($rawFilter)) {
            throw ValidationException::withMessages(['outlet_filter' => ['Filter outlet harus satu nilai.']]);
        }
        $filter = strtoupper(trim((string) ($rawFilter ?? '')));
        if ($filter !== '' && $filter !== 'ALL') {
            if (str_starts_with($filter, 'GROUP:')) {
                if ($filter !== 'GROUP:PT_'.$company) throw new AuthorizationException('Group PT lain tidak diperbolehkan.');
            } else $this->assertOutletInScope($scope, trim((string) $rawFilter));
        }
        if ($outletId !== null && trim((string) $outletId) !== '' && strtoupper(trim((string) $outletId)) !== 'ALL') {
            $this->assertOutletInScope($scope, trim((string) $outletId));
        }
        if ($outletIds !== null) {
            if (!is_array($outletIds)) throw ValidationException::withMessages(['outlet_ids' => ['outlet_ids harus berupa array.']]);
            foreach ($outletIds as $id) $this->assertOutletInScope($scope, (string) $id);
        }
    }
}
