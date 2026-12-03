<?php

namespace App\Http\Controllers\Api\V1\StockInventory;

use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\StockInventory\OutletShoppingRequestService;
use App\Services\StockInventory\OutletShoppingOpnameRecommendationV5I08Service; // ERP V5 I08
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OutletShoppingRequestController extends StockInventoryBaseController
{
    public function __construct(
        private readonly OutletShoppingRequestService $service,
        private readonly OutletShoppingOpnameRecommendationV5I08Service $opnameRecommendation, // ERP V5 I08: server scoped
    ) {
    }

    public function catalogs(Request $request): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->catalogs($outletId));
    }

    // ERP V5 I08: separate OS recommendation and idempotent draft creation.
    public function opnameRecommendations(Request $request): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $data = $request->validate(['as_of_date' => ['nullable', 'date_format:Y-m-d']]);
        return ApiResponse::ok($this->opnameRecommendation->preview($outletId, $data['as_of_date'] ?? null));
    }

    public function draftFromOpname(Request $request): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $data = $request->validate([
            'as_of_date' => ['nullable', 'date_format:Y-m-d'],
            'opname_id' => ['required', 'string', 'max:40'],
        ]);
        return ApiResponse::ok(
            $this->opnameRecommendation->createDraft($outletId, $data['as_of_date'] ?? null, $data['opname_id'], $request->user()),
            'Draft Outlet Shopping dari Stock Opname dibuat/dibuka. Belum disubmit.',
            201
        );
    }

    public function index(Request $request): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['draft', 'submitted'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        return ApiResponse::ok($this->service->paginate($outletId, $filters));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->show($id, $outletId));
    }

    public function store(Request $request): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $payload = $request->validate($this->draftRules(false));
        return ApiResponse::ok(
            $this->service->createDraft($outletId, $payload, $request->user()),
            'Draft Outlet Shopping dibuat; saldo stok tidak berubah.',
            201
        );
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $payload = $request->validate($this->draftRules(true));
        return ApiResponse::ok($this->service->updateDraft($id, $outletId, $payload, $request->user()));
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $payload = $request->validate(['lock_version' => ['required', 'integer', 'min:1']]);
        return ApiResponse::ok(
            $this->service->submit($id, $outletId, (int) $payload['lock_version'], $request->user()),
            'Outlet Shopping disubmit ke antrean FnB Outlet Request; bukan Fund Request Purchasing.'
        );
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $this->service->deleteDraft($id, $outletId, $request->user());
        return ApiResponse::ok(null, 'Draft Outlet Shopping dihapus.');
    }

    private function draftRules(bool $updating): array
    {
        $rules = [
            'request_date' => ['required', 'date_format:Y-m-d'],
            'needed_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:request_date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.sku_id' => ['required', 'string', 'distinct',
                Rule::exists('stk_skus', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'items.*.uom_id' => ['required', 'string', Rule::exists('stk_uoms', 'id')->where('is_active', true)],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:99999999999999'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
        ];
        if ($updating) {
            $rules['lock_version'] = ['required', 'integer', 'min:1'];
        } else {
            $rules['client_request_key'] = ['required', 'string', 'min:16', 'max:64'];
        }
        return $rules;
    }
}
