<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Backoffice\V17NavigationContextResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * V17-R05: authoritative, read-only picker/validator for the new Backoffice flow.
 * Intentionally DOES NOT modify the legacy outlet-scope middleware or POS sync APIs.
 */
final class V17CompanyScopeController extends Controller
{
    public function __construct(private readonly V17NavigationContextResolver $resolver)
    {
    }

    public function show(Request $request, string $groupCode)
    {
        $user = $request->user();
        if (! $user || ! (bool) $user->is_active) {
            return ApiResponse::error('Akun tidak aktif.', 'ACCOUNT_INACTIVE', 403);
        }
        $tokenName = strtolower((string) ($user->currentAccessToken()?->name ?? ''));
        if ($tokenName === 'pos' || str_starts_with($tokenName, 'pos:')) {
            return ApiResponse::error('Endpoint khusus sesi Backoffice.', 'BACKOFFICE_SESSION_REQUIRED', 403);
        }

        $group = strtolower(trim($groupCode));
        if (! in_array($group, ['tkj', 'warehouse'], true)) {
            return ApiResponse::error('Grup PT tidak dikenal.', 'INVALID_COMPANY_GROUP', 422);
        }
        $context = $this->resolver->resolve($user);
        $allowed = collect($context['company_groups'])->first(fn ($item) => $item['code'] === $group);
        if (! ($allowed['can_select'] ?? false)) {
            return ApiResponse::error('Assignment PT tidak mengizinkan grup ini.', 'PT_ACCESS_DENIED', 403);
        }

        // Do not accept APB under TKJ (nor BKJB/MDMF under Warehouse), even for admins.
        $codes = $group === 'tkj' ? ['BKJB', 'MDMF'] : ['APB'];
        $companyScope = (array) ($context['company_scope'] ?? []);
        $permitted = array_values(array_intersect($codes, (array) ($companyScope['company_codes'] ?? [])));
        // Reject structured/oversized query values before string conversion.
        // Old app clients use ordinary strings; V17 GET accepts no JSON/array scope.
        $rawCompany = $request->query('company_code', '');
        $rawOutlet = $request->query('outlet_id', '');
        if (!is_string($rawCompany) || !is_string($rawOutlet)
            || strlen($rawCompany) > 32 || strlen($rawOutlet) > 128) {
            return ApiResponse::error('Format filter PT/outlet tidak valid.', 'INVALID_SCOPE_FILTER', 422);
        }
        $requestedCompany = strtoupper(trim($rawCompany));
        $requestedOutlet = trim($rawOutlet);
        if ($requestedCompany !== '' && ! in_array($requestedCompany, $permitted, true)) {
            return ApiResponse::error('PT tidak ada dalam assignment yang diizinkan.', 'COMPANY_SCOPE_DENIED', 403);
        }
        if ($requestedOutlet !== '' && $requestedCompany === '') {
            return ApiResponse::error('Pilih PT sebelum memilih outlet.', 'COMPANY_REQUIRED', 422);
        }

        $allowedOutletMap = (array) ($companyScope['outlet_ids_by_company'] ?? []);
        $companyRows = [];
        foreach ($permitted as $code) {
            $allowedIds = array_values(array_unique(array_map('strval', (array) ($allowedOutletMap[$code] ?? []))));
            $rows = [];
            if ($allowedIds !== [] && Schema::hasTable('outlets') && Schema::hasTable('finance_outlet_company_mappings')) {
                $query = DB::table('outlets as o')
                    ->join('finance_outlet_company_mappings as m', 'm.outlet_id', '=', 'o.id')
                    ->where('m.is_active', true)
                    ->where('m.company_code', $code)
                    ->whereIn('o.id', $allowedIds);
                if (Schema::hasColumn('outlets', 'is_active')) {
                    $query->where('o.is_active', true);
                }
                $rows = $query->orderBy('o.name')->get(['o.id', 'o.code', 'o.name'])
                    ->map(fn ($o) => ['id' => (string) $o->id, 'code' => (string) $o->code, 'name' => (string) $o->name])
                    ->all();
            }
            $companyRows[] = ['code' => $code, 'name' => 'PT ' . $code, 'outlets' => $rows];
        }

        if ($requestedOutlet !== '') {
            $row = collect($companyRows)->firstWhere('code', $requestedCompany);
            if (! collect($row['outlets'] ?? [])->contains(fn ($o) => $o['id'] === $requestedOutlet)) {
                return ApiResponse::error('Outlet bukan bagian dari PT/assignment yang diizinkan.', 'OUTLET_SCOPE_DENIED', 403);
            }
        }

        return ApiResponse::ok([
            'contract_version' => 'v17-r05',
            'group_code' => $group,
            'companies' => $companyRows,
            'selection' => ['company_code' => $requestedCompany ?: null, 'outlet_id' => $requestedOutlet ?: null],
            'is_admin' => (bool) ($context['is_admin'] ?? false),
            'source' => (string) ($companyScope['source'] ?? 'none'),
            'unresolved' => (array) ($companyScope['unresolved'] ?? []),
        ]);
    }
}
