<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingItemSupplierRecapOptionsI10Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Suggestions only; same auth, outlet scope and View permission as report. */
final class OutletShoppingItemSupplierRecapOptionsI10Controller extends StockInventoryBaseController
{
    public function __invoke(Request $request, OutletShoppingItemSupplierRecapOptionsI10Service $service): JsonResponse
    {
        $outletId = $this->listOutletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;

        $validated = $request->validate([
            'type' => ['required', Rule::in(['supplier', 'item'])],
            'term' => ['required', 'string', 'min:2', 'max:100'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'status' => ['nullable', Rule::in(['all', 'draft', 'approved', 'realizing', 'completed', 'cancelled'])],
            'supplier_id' => ['nullable', 'string', 'max:36'],
            'sku_id' => ['nullable', 'string', 'max:36'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        if ((strtotime($validated['date_to']) - strtotime($validated['date_from'])) / 86400 > 370) {
            throw ValidationException::withMessages(['date_to' => ['Rentang tanggal maksimal 370 hari.']]);
        }
        $validated['term'] = trim($validated['term']);
        if (mb_strlen($validated['term']) < 2) {
            throw ValidationException::withMessages(['term' => ['Ketik minimal 2 karakter.']]);
        }
        $validated['status'] = $validated['status'] ?? 'all';
        $validated['supplier_id'] = trim((string) ($validated['supplier_id'] ?? ''));
        $validated['sku_id'] = trim((string) ($validated['sku_id'] ?? ''));
        $validated['page'] = (int) ($validated['page'] ?? 1);

        return ApiResponse::ok($service->search($outletId, $validated));
    }
}
