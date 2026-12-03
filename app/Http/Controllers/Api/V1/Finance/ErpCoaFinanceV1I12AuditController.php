<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpCoaFinanceV1\I12PayrollHppCogsCoaAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ErpCoaFinanceV1I12AuditController extends Controller
{
    public function __construct(private readonly I12PayrollHppCogsCoaAuditService $audit) {}

    public function catalog(Request $request, string $domain): JsonResponse
    {
        $v = $request->validate(['company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])]]);
        return $this->reply($this->audit->catalog($request, $v['company_code'], $domain));
    }

    public function sources(Request $request, string $domain): JsonResponse
    {
        $v = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])],
            'outlet_id' => ['nullable','string','size:26'],
            'date_from' => ['required','date_format:Y-m-d'],
            'date_to' => ['required','date_format:Y-m-d','after_or_equal:date_from'],
            'marking' => ['required', Rule::in(['UNMARKING','MARKING'])],
        ]);
        return $this->reply($this->audit->sources($request, $v['company_code'], $domain,
            $v['outlet_id'] ?? null, $v['date_from'], $v['date_to'], $v['marking']));
    }

    public function preview(Request $request, string $domain, string $id): JsonResponse
    {
        $v = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])],
            'marking' => ['required', Rule::in(['UNMARKING','MARKING'])],
        ]);
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $id)) abort(422, 'ID ULID tidak valid.');
        return $this->reply($this->audit->preview($request, $v['company_code'], $domain, $id, $v['marking']));
    }

    private function reply(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }
}
