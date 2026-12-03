<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * I02: active outlets of an already-authorized BKJB/MDMF PT.
 * This catalog grants NO company, menu, approval or Spatie permission.
 */
final class FundRequestV2I02OperationalOutletCatalog
{
    private const COMPANIES = ['BKJB', 'MDMF'];

    /** @return array<string,list<array{id:string,code:string,name:string,company_code:string,can_create:bool}>> */
    public function forCompanies(array $companyCodes, bool $canCreate): array
    {
        $requested = array_unique(array_map(static fn ($v): string => strtoupper(trim((string) $v)), $companyCodes));
        $companies = array_values(array_intersect(self::COMPANIES, $requested));
        $result = array_fill_keys($companies, []);
        if (!$companies || !$this->ready()) return $result;

        $seen = [];
        foreach ($this->baseQuery($companies)->orderBy('o.name')->orderBy('o.id')
            ->get(['o.id', 'o.code', 'o.name', 'm.company_code']) as $row) {
            $company = (string) $row->company_code;
            $id = (string) $row->id;
            if (isset($seen[$company][$id])) continue;
            $seen[$company][$id] = true;
            $result[$company][] = [
                'id' => $id,
                'code' => (string) ($row->code ?? ''),
                'name' => (string) ($row->name ?? ''),
                'company_code' => $company,
                'can_create' => $canCreate,
            ];
        }
        return $result;
    }

    /** Validate one outlet's PT, type, activity and effective Finance mapping. */
    public function contains(string $companyCode, ?string $outletId): bool
    {
        $company = strtoupper(trim($companyCode));
        if (!in_array($company, self::COMPANIES, true)
            || trim((string) $outletId) === '' || !$this->ready()) return false;

        return $this->baseQuery([$company])->where('o.id', $outletId)->exists();
    }

    private function ready(): bool
    {
        return Schema::hasTable('finance_companies')
            && Schema::hasTable('finance_outlet_company_mappings')
            && Schema::hasTable('outlets')
            && Schema::hasColumn('outlets', 'type');
    }

    private function baseQuery(array $companyCodes): \Illuminate\Database\Query\Builder
    {
        $today = now('Asia/Makassar')->toDateString();
        $query = DB::table('outlets as o')
            ->join('finance_outlet_company_mappings as m', 'm.outlet_id', '=', 'o.id')
            ->join('finance_companies as c', 'c.code', '=', 'm.company_code')
            ->whereIn('m.company_code', $companyCodes)
            ->where('c.is_active', true)
            ->where('m.is_active', true)
            ->whereRaw('LOWER(TRIM(o.type)) = ?', ['outlet'])
            ->where(fn ($q) => $q->whereNull('m.effective_from')->orWhereDate('m.effective_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('m.effective_to')->orWhereDate('m.effective_to', '>=', $today));

        if (Schema::hasColumn('outlets', 'is_active')) $query->where('o.is_active', true);
        return $query;
    }
}
