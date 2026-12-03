<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingSupplierRecapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class OutletShoppingSupplierRecapController extends StockInventoryBaseController
{
    public function __construct(private readonly OutletShoppingSupplierRecapService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $outletId = $this->listOutletId($request); // null ONLY for authenticated mode ALL.
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->index($outletId, $this->validated($request)));
    }

    public function export(Request $request): StreamedResponse|JsonResponse
    {
        $outletId = $this->listOutletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return $this->service->exportXlsx($outletId, $this->validated($request));
    }

    private function validated(Request $request): array
    {
        $filters = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $days = (strtotime($filters['date_to']) - strtotime($filters['date_from'])) / 86400;
        if ($days > 370) {
            throw ValidationException::withMessages([
                'date_to' => ['Rentang Rekap Supplier maksimal 370 hari.'],
            ]);
        }
        $filters['q'] = trim((string) ($filters['q'] ?? ''));
        $filters['per_page'] = (int) ($filters['per_page'] ?? 25);
        return $filters;
    }
}
