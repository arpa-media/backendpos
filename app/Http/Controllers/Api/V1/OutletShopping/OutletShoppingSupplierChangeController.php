<?php

namespace App\Http\Controllers\Api\V1\OutletShopping;

use App\Http\Controllers\Api\V1\StockInventory\StockInventoryBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\OutletShopping\OutletShoppingSupplierChangeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OutletShoppingSupplierChangeController extends StockInventoryBaseController
{
    public function __construct(private readonly OutletShoppingSupplierChangeService $service)
    {
    }

    public function options(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120']]);
        return ApiResponse::ok($this->service->options($id, $outletId, $data['q'] ?? null));
    }

    public function change(Request $request, string $id): JsonResponse
    {
        $outletId = $this->outletId($request);
        if ($outletId instanceof JsonResponse) return $outletId;
        $data = $request->validate([
            'lock_version' => ['required', 'integer', 'min:1'],
            'supplier_id' => ['required', 'string', 'max:36'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'client_change_key' => ['required', 'string', 'min:16', 'max:64'],
        ]);
        return ApiResponse::ok($this->service->change($id, $outletId, $data, $request->user()),
            'Supplier PO berubah. Status kembali Draft dan wajib Approve ulang. Pesan WhatsApp diperbarui.');
    }
}
