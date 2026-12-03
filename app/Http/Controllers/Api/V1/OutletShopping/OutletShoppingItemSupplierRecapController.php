<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingItemSupplierRecapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class OutletShoppingItemSupplierRecapController extends StockInventoryBaseController
{
    public function __construct(private readonly OutletShoppingItemSupplierRecapService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $outletId = $this->listOutletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->index($outletId, $this->filters($request)));
    }

    public function export(Request $request): StreamedResponse|JsonResponse
    {
        $outletId = $this->listOutletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return $this->service->exportXlsx($outletId, $this->filters($request));
    }

    private function filters(Request $request): array
    {
        $filters = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'status' => ['nullable', Rule::in(['all', 'draft', 'approved', 'realizing', 'completed', 'cancelled'])],
            'mode' => ['nullable', Rule::in(['summary', 'detail'])],
            'supplier_id' => ['nullable', 'string', 'max:36'],
            'sku_id' => ['nullable', 'string', 'max:36'],
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $days = (strtotime($filters['date_to']) - strtotime($filters['date_from'])) / 86400;
        if ($days > 370) {
            throw ValidationException::withMessages([
                'date_to' => ['Rentang tanggal maksimal 370 hari.'],
            ]);
        }
        $filters['status'] = $filters['status'] ?? 'all';
        $filters['mode'] = $filters['mode'] ?? 'summary';
        $filters['supplier_id'] = trim((string) ($filters['supplier_id'] ?? ''));
        $filters['sku_id'] = trim((string) ($filters['sku_id'] ?? ''));
        $filters['q'] = trim((string) ($filters['q'] ?? ''));
        $filters['per_page'] = (int) ($filters['per_page'] ?? 25);
        return $filters;
    }
}
