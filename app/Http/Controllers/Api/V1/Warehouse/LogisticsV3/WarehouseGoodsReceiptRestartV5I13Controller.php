<?php
namespace App\Http\Controllers\Api\V1\Warehouse\LogisticsV3;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Warehouse\LogisticsV3\WarehouseGoodsReceiptRestartV5I13Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WarehouseGoodsReceiptRestartV5I13Controller extends Controller
{
    public function __construct(private readonly WarehouseGoodsReceiptRestartV5I13Service $service) {}

    public function restart(Request $request, string $id): JsonResponse
    {
        $payload = $request->validate(['reason'=>['required','string','min:10','max:500']]);
        $warehouseId = trim((string) $request->attributes->get('warehouse_scope_id', ''));
        abort_if($warehouseId === '', 422, 'Pilih Warehouse terlebih dahulu.');
        return ApiResponse::ok($this->service->restart($warehouseId, $id, (string)$request->user()->id, trim($payload['reason'])),
            'Ulang GR berhasil. Outlet harus menginput ulang penerimaan; tidak ada double posting stok.');
    }
}
