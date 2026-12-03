<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpCoaFinanceV1\I09SettlementH1PreflightService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ErpCoaFinanceV1I09SettlementH1Controller extends Controller
{
    public function __construct(private readonly I09SettlementH1PreflightService $service) {}

    public function catalog(Request $request): JsonResponse
    {
        $company = $this->company($request);
        return $this->reply($this->service->catalog($company, $this->service->allowed($request, $company)));
    }

    public function sources(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'outlet_id' => ['required', 'string', 'size:26'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'marking' => ['required', Rule::in(['UNMARKING', 'MARKING'])],
        ]);
        $company = $data['company_code'];
        return $this->reply($this->service->sources($company, $this->service->allowed($request, $company),
            $data['outlet_id'], $data['date_from'], $data['date_to'], $data['marking']));
    }

    public function preview(Request $request): JsonResponse
    {
        $money = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,2})?$/D'];
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'outlet_id' => ['required', 'string', 'size:26'],
            'items' => ['required', 'array', 'min:1', 'max:25'],
            'items.*.source_id' => ['required', 'string', 'size:26', 'distinct'],
            'items.*.amount' => $money,
            'actual_bank_date' => ['required', 'date_format:Y-m-d'],
            'bank_reference' => ['required', 'string', 'min:4', 'max:140'],
            'bank_evidence_reference' => ['required', 'string', 'min:4', 'max:200'],
            'bank_received_amount' => $money,
            'mdr_amount' => $money,
            'admin_amount' => $money,
        ]);
        $company = $data['company_code'];
        return $this->reply($this->service->preview($data, $this->service->allowed($request, $company)));
    }

    private function company(Request $request): string
    {
        return $request->validate(['company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])]])['company_code'];
    }

    private function reply(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
