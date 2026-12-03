<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpCoaFinanceV1\I10CashPettyCoaAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ErpCoaFinanceV1I10CashPettyController extends Controller
{
    public function __construct(private readonly I10CashPettyCoaAuditService $service) {}

    public function pettyCatalog(Request $request): JsonResponse
    {
        return $this->reply($this->service->pettyCatalog($request, $this->company($request)));
    }

    public function pettyReports(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])],
            'outlet_id' => ['required','string','size:26'],
            'date_from' => ['required','date_format:Y-m-d'],
            'date_to' => ['required','date_format:Y-m-d','after_or_equal:date_from'],
        ]);
        $company = $data['company_code'];
        return $this->reply($this->service->pettyReports($company,
            $this->service->allowed($request, $company), $data['outlet_id'],
            $data['date_from'], $data['date_to']));
    }

    public function pettyPreview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])],
            'outlet_id' => ['required','string','size:26'],
            'report_id' => ['required','string','size:26'],
            'marking' => ['required', Rule::in(['UNMARKING','MARKING'])],
        ]);
        $company = $data['company_code'];
        return $this->reply($this->service->pettyPreview($company,
            $this->service->allowed($request, $company), $data['outlet_id'],
            $data['report_id'], $data['marking']));
    }

    public function treasuryCatalog(Request $request, string $type): JsonResponse
    {
        return $this->reply($this->service->treasuryCatalog($request, $this->company($request), $type));
    }

    public function treasurySources(Request $request, string $type): JsonResponse
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])],
            'date_from' => ['required','date_format:Y-m-d'],
            'date_to' => ['required','date_format:Y-m-d','after_or_equal:date_from'],
            'marking' => ['required', Rule::in(['UNMARKING','MARKING'])],
        ]);
        return $this->reply($this->service->treasurySources($request, $data['company_code'],
            $type, $data['date_from'], $data['date_to'], $data['marking']));
    }

    public function treasuryPreview(Request $request, string $type, string $id): JsonResponse
    {
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $id)) abort(422, 'Treasury ULID tidak valid.');
        return $this->reply($this->service->treasuryPreview($request,
            $this->company($request), $type, $id));
    }

    private function company(Request $request): string
    {
        return $request->validate(['company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])]])['company_code'];
    }

    private function reply(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }
}
