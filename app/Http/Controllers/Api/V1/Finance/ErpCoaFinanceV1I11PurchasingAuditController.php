<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpCoaFinanceV1\I11StockShoppingCanonicalAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ErpCoaFinanceV1I11PurchasingAuditController extends Controller
{
    public function __construct(private readonly I11StockShoppingCanonicalAuditService $audit) {}

    public function catalog(Request $request, string $domain): JsonResponse
    {
        $input = $request->validate(['company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])]]);
        return $this->reply($this->audit->catalog($request, $input['company_code'], $domain));
    }

    public function sources(Request $request, string $domain): JsonResponse
    {
        $input = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])],
            'outlet_id' => ['nullable', 'string', 'size:26'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'marking' => ['required', Rule::in(['UNMARKING', 'MARKING'])],
        ]);
        return $this->reply($this->audit->sources($request, $input['company_code'], $domain,
            $input['outlet_id'] ?? null, $input['date_from'], $input['date_to'], $input['marking']));
    }

    public function preview(Request $request, string $domain, string $eventId): JsonResponse
    {
        $input = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB','MDMF','APB'])],
            'marking' => ['required', Rule::in(['UNMARKING', 'MARKING'])],
        ]);
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/i', $eventId)) abort(422, 'Event ULID tidak valid.');
        return $this->reply($this->audit->preview($request, $input['company_code'], $domain,
            $eventId, $input['marking']));
    }

    private function reply(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }
}
