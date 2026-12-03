<?php

namespace App\Http\Controllers\Api\V1\Warehouse\LogisticsV3;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Warehouse\LogisticsV3\WarehouseLogisticsV3Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** V5-I12 readiness is explicitly scoped and guarded by route Access Matrix permission. */
final class WarehouseCheckerReadyV5I12Controller extends Controller
{
    public function __construct(private readonly WarehouseLogisticsV3Service $service) {}

    public function update(Request $request, string $prepareId, string $itemId): JsonResponse
    {
        $payload = $request->validate(['ready'=>['required','boolean']]);
        $warehouseId = trim((string) $request->attributes->get('warehouse_scope_id', ''));
        abort_if($warehouseId === '', 422, 'Pilih Warehouse terlebih dahulu.');
        return ApiResponse::ok($this->service->setItemReady(
            $warehouseId, $prepareId, $itemId, (bool) $payload['ready'], (string) $request->user()->id,
        ), 'Kesiapan item berhasil diperbarui.');
    }
}
