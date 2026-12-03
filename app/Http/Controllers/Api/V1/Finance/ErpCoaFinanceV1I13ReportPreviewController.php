<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpCoaFinanceV1\I13ReportScopeMarkingPreviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ErpCoaFinanceV1I13ReportPreviewController extends Controller
{
    public function __construct(private readonly I13ReportScopeMarkingPreviewService $report) {}

    public function catalog(Request $request): JsonResponse
    {
        return $this->reply($this->report->catalog($request));
    }

    public function preview(Request $request, string $report): JsonResponse
    {
        $v = $request->validate([
            'scope' => ['required', Rule::in(['OUTLET','PT','COMBINED'])],
            'company_code' => ['nullable', Rule::in(['BKJB','MDMF','APB'])],
            'outlet_id' => ['nullable','string','size:26'],
            'marking' => ['nullable', Rule::in(['UNMARKING','MARKING'])],
            'date_from' => ['nullable','date_format:Y-m-d'],
            'date_to' => ['nullable','date_format:Y-m-d','after_or_equal:date_from'],
            'as_of' => ['nullable','date_format:Y-m-d'],
        ]);
        return $this->reply($this->report->preview($request, $report, $v));
    }

    private function reply(array $result): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $result])
            ->header('Cache-Control', 'private, no-store');
    }
}
