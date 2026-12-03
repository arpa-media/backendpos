<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingOrderRecapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OutletShoppingOrderRecapController extends StockInventoryBaseController
{
    public function __construct(private readonly OutletShoppingOrderRecapService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return ApiResponse::ok($this->service->index($outletId, $this->filters($request)));
    }

    public function export(Request $request): StreamedResponse|JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return $this->service->exportCsv($outletId, $this->filters($request));
    }

    /** I22: XLSX is additive; existing CSV export stays unchanged. */
    public function exportXlsx(Request $request): StreamedResponse|JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        return $this->service->exportXlsx($outletId, $this->filters($request));
    }

    private function filters(Request $request): array
    {
        $filters = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'mode' => ['nullable', Rule::in(['daily', 'line'])],
            'status' => ['nullable', Rule::in(['completed', 'realizing'])],
            'supplier_id' => ['nullable', 'string', 'max:36'],
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $days = ((int) strtotime($filters['date_to']) - (int) strtotime($filters['date_from'])) / 86400;
        if ($days > 370) throw ValidationException::withMessages([
            'date_to' => ['Rentang rekap maksimal 370 hari. Pilih rentang lebih pendek.'],
        ]);
        $filters['mode'] = $filters['mode'] ?? 'daily';
        $filters['status'] = $filters['status'] ?? 'completed';
        return $filters;
    }
}
