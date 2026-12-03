<?php

namespace App\Http\Controllers\Api\V1\GeneralAffair;

use App\Http\Controllers\Controller;
use App\Services\GeneralAffair\GaInventoryAuditMonthlyV19I09Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class GaInventoryAuditMonthlyV19I09Controller extends Controller
{
    public function __construct(private readonly GaInventoryAuditMonthlyV19I09Service $service) {}

    public function meta(Request $request): JsonResponse
    {
        $companies = Schema::hasTable('finance_companies')
            ? DB::table('finance_companies')->where('is_active', true)->orderBy('code')->get(['code','name'])
            : collect();
        return response()->json(['data' => [
            'companies' => $companies,
            'outlets' => $this->service->outlets($request),
            'year' => (int) now('Asia/Makassar')->year,
            'month' => (int) now('Asia/Makassar')->month,
        ]]);
    }

    public function summary(Request $request): JsonResponse
    {
        $filter = $this->periodFilter($request);
        return response()->json(['data' => $this->service->report(
            $request, $filter['year'], $filter['month'], $filter['company_code'] ?? null, $filter['outlet_id'] ?? null,
        )]);
    }

    public function export(Request $request)
    {
        $filter = $this->periodFilter($request);
        return $this->service->export(
            $request, $filter['year'], $filter['month'], $filter['company_code'] ?? null, $filter['outlet_id'] ?? null,
        );
    }

    public function lines(Request $request, string $auditId): JsonResponse
    {
        $filter = $request->validate(['page' => ['nullable','integer','min:1']]);
        return response()->json(['data' => $this->service->auditLines($request, $auditId, (int) ($filter['page'] ?? 1))]);
    }

    public function saveDamage(Request $request, string $auditId, string $lineId): JsonResponse
    {
        $data = $request->validate([
            'damaged_qty' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'damage_note' => ['nullable', 'string', 'max:1000'],
        ]);
        $result = $this->service->saveDamage($request, $auditId, $lineId,
            (float) $data['damaged_qty'], filled($data['damage_note'] ?? null) ? trim($data['damage_note']) : null);
        return response()->json(['data' => $result, 'message' => 'Qty rusak tersimpan sebagai data tambahan audit.']);
    }

    public function purchases(Request $request): JsonResponse
    {
        $filter = $this->periodFilter($request);
        $page = (int) ($request->validate(['page' => ['nullable','integer','min:1']])['page'] ?? 1);
        return response()->json(['data' => $this->service->purchaseCandidates(
            $request, $filter['year'], $filter['month'], $filter['company_code'] ?? null,
            $filter['outlet_id'] ?? null, $page,
        )]);
    }

    public function verifyPurchase(Request $request, string $movementId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['CONFIRMED','REJECTED'])],
            'verified_qty' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'document_reference' => ['nullable', 'string', 'max:180'],
            'verification_note' => ['nullable', 'string', 'max:3000'],
        ]);
        $result = $this->service->verifyPurchase($request, $movementId, $data['status'],
            (float) $data['verified_qty'], filled($data['document_reference'] ?? null) ? trim($data['document_reference']) : null,
            filled($data['verification_note'] ?? null) ? trim($data['verification_note']) : null);
        return response()->json(['data' => $result, 'message' => 'Verifikasi pembelian tersimpan dan tercatat pada audit trail.']);
    }

    private function periodFilter(Request $request): array
    {
        return $request->validate([
            'year' => ['required','integer','min:2020','max:2100'],
            'month' => ['required','integer','min:1','max:12'],
            'company_code' => ['nullable', Rule::in(['BKJB','MDMF','APB'])],
            'outlet_id' => ['nullable','ulid'],
        ]);
    }
}
