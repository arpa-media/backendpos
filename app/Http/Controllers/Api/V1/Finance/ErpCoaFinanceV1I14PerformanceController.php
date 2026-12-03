<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpCoaFinanceV1\I14PerformanceAccessAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ErpCoaFinanceV1I14PerformanceController extends Controller
{
    public function __construct(private readonly I14PerformanceAccessAuditService $service) {}

    public function catalog(Request $request, string $report): JsonResponse
    {
        return $this->response($this->service->catalog($request, $report));
    }

    public function audit(Request $request, string $report): JsonResponse
    {
        $filters = $request->validate([
            'scope' => ['required', Rule::in(['OUTLET', 'PT', 'COMBINED'])],
            'company_code' => ['nullable', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'outlet_id' => ['nullable', 'string', 'size:26'],
            'marking' => ['nullable', Rule::in(['MARKING', 'UNMARKING'])],
            'as_of' => ['nullable', 'date_format:Y-m-d'],
        ]);
        return $this->response($this->service->audit($request, $report, $filters));
    }

    private function response(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }
}
