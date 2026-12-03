<?php

namespace App\Http\Controllers\Api\V1\Warehouse\PurchasingV3;

use App\Http\Controllers\Api\V1\Warehouse\Procurement\WarehouseProcurementBaseController;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Warehouse\PurchasingV3\WarehouseStockInV5I11ReadService;
use App\Services\Warehouse\PurchasingV3\WarehouseStockInV13I18Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WarehouseStockInV5I11Controller extends WarehouseProcurementBaseController
{
    public function __construct(
        private readonly WarehouseStockInV5I11ReadService $read,
        private readonly WarehouseStockInV13I18Service $lifecycle,
    ) {}

    public function queue(Request $request): JsonResponse
    {
        $warehouse = $this->warehouseId($request);
        if ($warehouse instanceof JsonResponse) return $warehouse;
        $filters = $request->validate([
            'status' => ['nullable', 'in:stock_in_prepare,completed,generated'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
        ]);
        return ApiResponse::ok($this->read->queue($warehouse, $filters));
    }

    public function detail(Request $request, string $id): JsonResponse
    {
        $warehouse = $this->warehouseId($request);
        if ($warehouse instanceof JsonResponse) return $warehouse;
        return ApiResponse::ok($this->read->detail($id, $warehouse));
    }

    public function restart(Request $request, string $id): JsonResponse
    {
        $warehouse = $this->warehouseId($request);
        if ($warehouse instanceof JsonResponse) return $warehouse;
        $payload = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'confirm' => ['required', 'in:RESTART_STOCK_IN_CHECK'],
        ]);
        return ApiResponse::ok($this->lifecycle->restart(
            $id, $warehouse, (string) $request->user()->id, $payload['reason']
        ), 'Pengecekan Stock In dimulai ulang. Riwayat penerimaan siklus sebelumnya tetap tersimpan.');
    }
}
