<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpCoaFinanceV1\I06CanonicalGlBridgeService;
use App\Support\OutletScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ErpCoaFinanceV1I06BridgeController extends Controller
{
    public function __construct(private readonly I06CanonicalGlBridgeService $bridge) {}

    public function catalog(Request $request): JsonResponse
    {
        $data = $request->validate(['company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])]]);
        $allowed = $this->bridge->allowed($request, $data['company_code']);
        return $this->reply($this->bridge->catalog($data['company_code'], $allowed));
    }

    public function propose(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'canonical_coa_id' => ['required', 'string', 'size:26'],
            'legacy_coa_id' => ['required', 'string', 'size:26'],
            'v11_coa_id' => ['nullable', 'string', 'size:26'],
            'review_note' => ['required', 'string', 'min:15', 'max:500'],
            'acknowledge_code_difference' => ['sometimes', 'boolean'],
        ]);
        $this->bridge->allowed($request, $data['company_code']);
        return $this->reply($this->bridge->propose($data, (string) $request->user()->id));
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'outlet_id' => ['nullable', 'string', 'size:26'],
            'source_module' => ['required', Rule::in(I06CanonicalGlBridgeService::MODULES)],
            'source_identity' => ['required', 'string', 'min:3', 'max:110'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'journal_date' => ['nullable', 'date_format:Y-m-d'],
            'marking' => ['nullable', Rule::in(['UNMARKING', 'MARKING'])],
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.canonical_coa_id' => ['required', 'string', 'size:26'],
            'lines.*.debit' => ['required'],
            'lines.*.credit' => ['required'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
        ]);
        $data['journal_date'] = $data['journal_date'] ?? $data['business_date'];
        $data['marking'] = $data['marking'] ?? 'UNMARKING';
        $allowed = $this->bridge->allowed($request, $data['company_code']);
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && ! OutletScope::isLocked($request);
        return $this->reply($this->bridge->preview($data, $allowed, $corporate));
    }

    public function history(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $allowed = $this->bridge->allowed($request, $data['company_code']);
        return $this->reply($this->bridge->historySample($data['company_code'], $allowed,
            $data['date_from'] ?? null, $data['date_to'] ?? null));
    }

    private function reply(array $data): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }
}
