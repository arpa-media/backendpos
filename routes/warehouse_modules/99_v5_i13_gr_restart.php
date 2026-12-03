<?php
use App\Http\Controllers\Api\V1\Warehouse\LogisticsV3\WarehouseGoodsReceiptRestartV5I13Controller;
use App\Http\Middleware\ResolveWarehouseScope;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/warehouse/logistics-v3')
    ->middleware(['api', 'auth:sanctum', ResolveWarehouseScope::class])
    ->group(function (): void {
        Route::post('/goods-receipts/{id}/restart', [WarehouseGoodsReceiptRestartV5I13Controller::class, 'restart'])
            ->middleware('permission_or_snapshot:warehouse.receiving.monitor.update,warehouse.receiving.goods_receipt.generate')
            ->name('warehouse.v5-i13.goods-receipts.restart');
    });
