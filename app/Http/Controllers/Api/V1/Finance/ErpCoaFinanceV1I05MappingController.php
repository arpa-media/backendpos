<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpCoaFinanceV1\I05OutletPaymentMappingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ErpCoaFinanceV1I05MappingController extends Controller
{
    public function __construct(private readonly I05OutletPaymentMappingService $service) {}

    public function catalogs(Request $request): JsonResponse
    {
        $data = $request->validate(['company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])]]);
        $allowed = $this->service->allowedOutlets($request, $data['company_code']);
        return $this->reply($this->service->catalogs($data['company_code'], $allowed));
    }

    public function alias(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'outlet_id' => ['required', 'string', 'size:26'],
            'company_outlet_code' => ['required', 'string', 'max:12'],
            'outlet_short_code' => ['required', 'string', 'max:20'],
        ]);
        $allowed = $this->service->allowedOutlets($request, $data['company_code']);
        return $this->reply($this->service->upsertAlias($data, (string) $request->user()->id, $allowed));
    }

    public function mapping(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'outlet_id' => ['required', 'string', 'size:26'],
            'payment_method_id' => ['required', 'string', 'size:26'],
            'mapping_role' => ['required', Rule::in(I05OutletPaymentMappingService::PAYMENT_ROLES)],
            'canonical_coa_id' => ['required', 'string', 'size:26'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $allowed = $this->service->allowedOutlets($request, $data['company_code']);
        return $this->reply($this->service->upsertMapping($data, (string) $request->user()->id, $allowed));
    }

    private function reply(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'no-store, private');
    }
}
