<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Services\ErpCoaFinanceV1\I07SalesReconciliationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Auth + Access Matrix is enforced at the route; PT/outlet scope at service level. */
final class ErpCoaFinanceV1I07SalesReconciliationController extends Controller
{
    public function __construct(private readonly I07SalesReconciliationService $service) {}

    public function options(Request $request): JsonResponse
    {
        $data = $request->validate(['company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])]]);
        $allowed = $this->service->allowed($request, $data['company_code']);
        return $this->reply($this->service->options($data['company_code'], $allowed));
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'outlet_id' => ['nullable', 'string', 'size:26'],
        ]);
        $allowed = $this->service->allowed($request, $data['company_code']);
        return $this->reply(['items' => $this->service->list($data['company_code'], $allowed,
            $data['business_date'], $data['outlet_id'] ?? null), 'limit' => 50]);
    }

    public function preview(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'company_code' => ['required', Rule::in(['BKJB', 'MDMF', 'APB'])],
            'marking' => ['nullable', Rule::in(['UNMARKING', 'MARKING', 'ALL'])],
        ]);
        $allowed = $this->service->allowed($request, $data['company_code']);
        return $this->reply($this->service->preview($id, $data['company_code'], $allowed,
            $data['marking'] ?? 'UNMARKING'));
    }

    private function reply(array $payload): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $payload])
            ->header('Cache-Control', 'private, no-store');
    }
}
