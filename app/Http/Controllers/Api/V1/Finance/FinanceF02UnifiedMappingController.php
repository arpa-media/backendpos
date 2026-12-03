<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpRaV1\I12I13FinanceAuthority;
use App\Services\ErpV11\I09CompanyCoaMappingService;
use App\Services\Finance\FinanceF02MappingAccountRules;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Read-only, scoped I09 coverage for the existing V11 reconciliation/settlement consumers. */
final class FinanceF02UnifiedMappingController extends Controller
{
    public function __construct(
        private readonly I09CompanyCoaMappingService $mapper,
        private readonly I12I13FinanceAuthority $rights,
    ) {}

    public function scope(Request $request): JsonResponse
    {
        $this->rights->actor($request, false);
        $this->mapper->assertReady();
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            // Existing char(26) IDs may use non-canonical/lowercase characters.
            // Validate the exact DB scope below; do not assume Crockford ULID alphabet.
            'outlet_id' => ['nullable', 'string', 'size:26'],
            'payment_method_id' => ['nullable', 'string', 'size:26'],
        ]);
        $company = $data['company_code'];
        $outlet = $data['outlet_id'] ?? null;
        $payment = $data['payment_method_id'] ?? null;
        if ($payment && !$outlet) {
            throw ValidationException::withMessages(['outlet_id' => ['Pilih outlet sebelum payment method.']]);
        }

        $roles = [];
        foreach (I09CompanyCoaMappingService::COMPANY_ROLES as $role) $roles[] = [$role, null, null, 'PT'];
        if ($outlet) {
            foreach (I09CompanyCoaMappingService::OUTLET_ROLES as $role) $roles[] = [$role, $outlet, null, 'OUTLET'];
        }
        if ($payment) {
            foreach (I09CompanyCoaMappingService::PAYMENT_ROLES as $role) $roles[] = [$role, $outlet, $payment, 'PAYMENT'];
        }

        $keys = [];
        foreach ($roles as [$role, $o, $p]) {
            $this->mapper->validateScope($company, $o, $p, $role);
            $keys[] = I09CompanyCoaMappingService::mappingKey($company, $o, $p, $role);
        }

        $found = DB::table('finance_v11_coa_mappings as m')
            ->leftJoin('finance_v11_company_coas as c', 'c.id', '=', 'm.coa_id')
            ->where('m.company_code', $company)->whereIn('m.mapping_key', $keys)
            ->get(['m.mapping_key', 'm.mapping_type', 'm.company_code', 'm.outlet_id',
                'm.payment_method_id', 'm.coa_id', 'm.is_active', 'm.updated_at',
                'c.company_code as coa_company_code', 'c.code as coa_code',
                'c.name as coa_name', 'c.account_type', 'c.is_active as coa_active',
                'c.is_postable', 'c.is_header'])->keyBy('mapping_key');

        $result = [];
        foreach ($roles as [$role, $o, $p, $scope]) {
            $key = I09CompanyCoaMappingService::mappingKey($company, $o, $p, $role);
            $row = $found->get($key);
            $consistent = $row && (string) $row->mapping_type === $role
                && (string) $row->company_code === $company
                && (string) ($row->outlet_id ?? '') === (string) ($o ?? '')
                && (string) ($row->payment_method_id ?? '') === (string) ($p ?? '');
            $valid = $consistent && (string) $row->coa_company_code === $company
                && (bool) $row->coa_active && (bool) $row->is_postable && !(bool) $row->is_header
                && FinanceF02MappingAccountRules::allows($role, (string) $row->account_type, (string) $row->coa_name);
            $status = !$row ? 'BELUM_DIPETAKAN'
                : (!$consistent ? 'SCOPE_BERMASALAH'
                : (!(bool) $row->is_active ? 'NONAKTIF' : ($valid ? 'SIAP' : 'PERLU_KOREKSI')));
            $result[] = [
                'role' => $role, 'label' => FinanceF02MappingAccountRules::ROLES[$role]['label'],
                'types' => FinanceF02MappingAccountRules::ROLES[$role]['types'],
                'scope' => $scope, 'status' => $status,
                'coa_id' => $row && $consistent ? (string) $row->coa_id : null,
                'coa_code' => $row?->coa_code, 'coa_name' => $row?->coa_name,
            ];
        }

        return response()->json(['data' => [
            'contract' => 'ERP-FIX-FINANCE-F02', 'company_code' => $company,
            'outlet_id' => $outlet, 'payment_method_id' => $payment,
            'roles' => $result, 'ready' => count(array_filter($result,
                static fn (array $r): bool => $r['status'] === 'SIAP')),
            'total' => count($result), 'database_writes' => 0, 'gl_posted' => false,
        ]]);
    }
}
